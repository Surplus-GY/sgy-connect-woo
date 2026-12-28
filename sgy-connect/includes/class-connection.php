<?php
/** The connection between this website and one Surplus-GY seller account: making it, watching it and ending it. */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Connection
{
    /** Connected, and this is the website that was connected. Nothing is sent or received otherwise. */
    public static function ready()
    {
        return ( new SGY_Connect_Client() )->is_configured() && ! self::is_copy();
    }

    /** This website without the protocol, "www." or a closing slash. */
    public static function site()
    {
        return preg_replace('#^https?://(www\.)?#', '', untrailingslashit(strtolower((string) get_option('home'))));
    }

    /**
     * A staging or test copy of a shop holds the same key and the same links, so whatever is tried out there would
     * change the real listings. It stays quiet until somebody says which of the two this website is.
     */
    public static function is_copy()
    {
        $connected = (string) get_option('sgy_connect_site', '');

        return $connected !== '' && $connected !== self::site();
    }

    /**
     * Try a key, and keep it only when Surplus-GY accepts it.
     *
     * @return array{ok: bool, message: string, environment?: string, direct?: bool}
     */
    public static function connect($keyId, $secret, $base = null)
    {
        $client = new SGY_Connect_Client($keyId, $secret, $base);
        if (! $client->is_configured()) {
            return ['ok' => false, 'message' => __('Enter both the Key ID and the Secret.', 'sgy-connect')];
        }
        $res = $client->get('/ping');
        if (! $res['ok']) {
            return ['ok' => false, 'message' => self::explain($res)];
        }

        update_option('sgy_connect_key_id', $keyId, false);
        update_option('sgy_connect_secret', $secret, false);
        if ($base !== null) {
            update_option('sgy_connect_base_override', $base, false);
        }
        // Another seller account, or test instead of live: the links of the old one point at listings that are not its own.
        $account = $client->environment() . ':' . (int) (isset($res['data']['vendor_id']) ? $res['data']['vendor_id'] : 0);
        if (! in_array(get_option('sgy_connect_account', ''), ['', $account], true)) {
            SGY_Connect_Link::forget_all();
            delete_option(SGY_Connect_Settings::SENT_ONCE);
        }
        update_option('sgy_connect_account', $account, false);
        update_option('sgy_connect_site', self::site(), false);
        delete_option('sgy_connect_problem');
        SGY_Connect_Schema::flush();
        SGY_Connect_Plugin::schedule(true);
        $direct = self::register_callback(new SGY_Connect_Client());

        return [
            'ok'          => true,
            'environment' => $client->environment(),
            'direct'      => $direct,
            'message'     => $direct
                ? __('Connected. Sales on Surplus-GY reach this shop as they happen.', 'sgy-connect')
                : __('Connected. Surplus-GY cannot reach this website directly, so the shop asks for sales every five minutes instead.', 'sgy-connect'),
        ];
    }

    /** Tell Surplus-GY where to send its messages. @return bool whether a test message arrived */
    public static function register_callback(SGY_Connect_Client $client)
    {
        $secret = (string) get_option('sgy_connect_webhook_secret', '');
        if ($secret === '') {
            $secret = wp_generate_password(48, false, false);
            update_option('sgy_connect_webhook_secret', $secret, false);
        }
        $res = $client->post('/webhooks/register', ['webhook_url' => SGY_Connect_Webhook::callback_url(), 'webhook_secret' => $secret]);
        $direct = $res['ok'] && ! empty($res['data']['reachable']);
        $reason = $direct ? '' : (string) (isset($res['data']['reason']) && $res['data']['reason'] ? $res['data']['reason'] : $res['error']);
        update_option('sgy_connect_callback', ['direct' => $direct, 'reason' => $reason, 'at' => time()], false);
        SGY_Connect_Logger::log('outbound', 'connect', $direct ? 'ok' : 'skipped', $direct ? 'Surplus-GY reaches this shop directly' : 'Surplus-GY cannot reach this shop directly (' . $reason . '); it collects sales every five minutes');

        return $direct;
    }

    public static function is_direct()
    {
        $callback = (array) get_option('sgy_connect_callback', []);

        return ! empty($callback['direct']);
    }

    /** End the connection. The listings stay on Surplus-GY, and so does what this shop knows of them, for a later return. */
    public static function disconnect($tellSurplus = true)
    {
        if ($tellSurplus) {
            ( new SGY_Connect_Client() )->post('/disconnect', []);
        }
        foreach (['key_id', 'secret', 'webhook_secret', 'site', 'callback', 'problem', 'send_job', 'import_job', 'check'] as $key) {
            delete_option('sgy_connect_' . $key);
        }
        SGY_Connect_Plugin::unschedule();
        SGY_Connect_Schema::flush();
        SGY_Connect_Logger::log('outbound', 'disconnect', 'ok', 'Disconnected from Surplus-GY');
    }

    /** This website is a copy: it lets go of the connection without a word to Surplus-GY, which still serves the real shop. */
    public static function release_copy()
    {
        self::disconnect(false);
        delete_option('sgy_connect_account');
        delete_option(SGY_Connect_Settings::SENT_ONCE);
        SGY_Connect_Link::forget_all();
    }

    /** The shop has a new address. */
    public static function move_here()
    {
        update_option('sgy_connect_site', self::site(), false);

        return self::register_callback(new SGY_Connect_Client());
    }

    /** Keep or clear the problem that stops everything, so the seller sees it on every screen until it is solved. */
    public static function note(array $res)
    {
        if ($res['ok']) {
            if (get_option('sgy_connect_problem')) {
                delete_option('sgy_connect_problem');
            }
        } elseif (in_array($res['status'], [401, 403], true)) {
            update_option('sgy_connect_problem', ['message' => self::explain($res), 'at' => time()], false);
        }
    }

    /** A refusal in the seller's words. */
    public static function explain(array $res)
    {
        if ($res['status'] === 0) {
            return $res['error'] === 'base_override_refused'
                ? __('A live key can only be used with surplusgy.com.', 'sgy-connect')
                /* translators: %s: the technical reason */
                : sprintf(__('Surplus-GY could not be reached (%s). Try again in a few minutes.', 'sgy-connect'), $res['error']);
        }
        if ($res['status'] === 401) {
            return $res['error'] === 'timestamp_out_of_window'
                ? __('This website\'s clock is wrong by more than five minutes, so Surplus-GY refused the request. Ask your web host to correct it.', 'sgy-connect')
                : __('Surplus-GY does not accept this key any more. Create a new one under Connected stores on your Surplus-GY dashboard and connect again.', 'sgy-connect');
        }
        if (! empty($res['data']['message'])) {
            return (string) $res['data']['message'];
        }
        if (! empty($res['data']['errors'])) {
            return implode(' ', (array) $res['data']['errors']);
        }

        /* translators: %s: the technical reason */
        return sprintf(__('Surplus-GY refused the request (%s).', 'sgy-connect'), $res['error']);
    }
}
