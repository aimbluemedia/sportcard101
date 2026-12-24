<?php
declare(strict_types=1);

namespace SportCard101;

/**
 * Pushes each sent deal alert into Kit (formerly ConvertKit) as a broadcast,
 * so the same picks can go out to the mailing list.
 *
 * V4 API: POST https://api.kit.com/v4/broadcasts, authenticated with an
 * X-Kit-Api-Key header. Kit decides draft vs scheduled purely from send_at —
 * a null send_at leaves the broadcast sitting in Kit as a draft, which is the
 * default here. Nothing in this class can mail your list on its own; that
 * takes either a click in Kit or turning kit_send_after_minutes on.
 */
final class Kit
{
    public const ENDPOINT = 'https://api.kit.com/v4/broadcasts';

    /** Overridable so the integration can be pointed at a test server. */
    private static function endpoint(array $cfg): string
    {
        $url = trim((string) ($cfg['endpoint'] ?? ''));
        return $url !== '' ? $url : self::ENDPOINT;
    }
    private const TIMEOUT = 20;

    /** Last transport/API error, for the Alerts page. */
    public static string $lastError = '';

    /** Is the AUTOMATIC push on? Needs both the switch and a key. */
    public static function enabled(array $cfg): bool
    {
        return ($cfg['enabled'] ?? false) && self::hasKey($cfg);
    }

    /**
     * Is there a key to talk to Kit with? The manual test button uses this
     * rather than enabled(), because verifying the key is exactly what you
     * do BEFORE switching the automatic push on.
     */
    public static function hasKey(array $cfg): bool
    {
        return trim((string) ($cfg['api_key'] ?? '')) !== '';
    }

    /**
     * Create a broadcast from the matches that just went out by email.
     *
     * @param array<int,array<string,mixed>> $display rows from DealAlerts::displayFields
     * @return array{0:bool,1:string,2:?int} [ok, message, broadcast id]
     */
    public static function broadcast(array $cfg, array $display): array
    {
        if (!$display) {
            return [false, 'Nothing to send.', null];
        }
        if (!self::enabled($cfg)) {
            return [false, 'Kit is off or has no API key.', null];
        }

        $n       = count($display);
        $subject = self::subject($cfg, $n);
        $body    = self::content($cfg, $display);

        $payload = [
            // Required by the API, every one of them.
            'content'           => $body,
            'description'       => 'SportCard101 deal alert — ' . $n . ' ' . ($n === 1 ? 'pick' : 'picks')
                                   . ' — ' . date('M j, Y g:ia'),
            'public'            => (bool) ($cfg['public'] ?? false),
            'published_at'      => date('c'),
            'preview_text'      => self::previewText($display),
            'subject'           => $subject,
            'subscriber_filter' => self::filter($cfg),
        ];

        // Optional. Omitted means "use the account default".
        if (($cfg['template_id'] ?? 0) > 0) {
            $payload['email_template_id'] = (int) $cfg['template_id'];
        }
        if (trim((string) ($cfg['from_email'] ?? '')) !== '') {
            $payload['email_address'] = trim((string) $cfg['from_email']);
        }

        // THE ONLY THING THAT MAKES THIS MAIL ANYONE. Null (the default) files
        // the broadcast as a draft and waits for a human.
        $delay = (int) ($cfg['send_after_minutes'] ?? 0);
        $payload['send_at'] = $delay > 0 ? date('c', time() + $delay * 60) : null;

        return self::post($cfg, $payload);
    }

    /**
     * Does the saved key work? Used by the Settings "Test" button. Lists
     * broadcasts rather than creating one, so testing never leaves litter in
     * the user's Kit account.
     */
    public static function testConnection(array $cfg): array
    {
        $key = trim((string) ($cfg['api_key'] ?? ''));
        if ($key === '') {
            return [false, 'No API key saved.'];
        }

        [$code, $raw, $err] = self::http('GET', self::endpoint($cfg) . '?per_page=1', $key, null);

        if ($err !== '') {
            return [false, 'Could not reach Kit: ' . $err];
        }
        if ($code === 401) {
            return [false, 'Kit rejected that API key (HTTP 401). Check it is a V4 key from Kit → Settings → Developer.'];
        }
        if ($code >= 400) {
            return [false, 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw)];
        }
        return [true, 'Connected. Kit accepted the key.'];
    }

    // ------------------------------------------------------------------ guts

    /** @return array{0:bool,1:string,2:?int} */
    private static function post(array $cfg, array $payload): array
    {
        [$code, $raw, $err] = self::http(
            'POST',
            self::endpoint($cfg),
            trim((string) $cfg['api_key']),
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );

        if ($err !== '') {
            self::$lastError = 'Could not reach Kit: ' . $err;
            return [false, self::$lastError, null];
        }
        if ($code >= 400) {
            self::$lastError = 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw);
            return [false, self::$lastError, null];
        }

        $json = json_decode((string) $raw, true);
        $id   = is_array($json) ? ($json['broadcast']['id'] ?? null) : null;
        self::$lastError = '';

        return [true, 'Broadcast created in Kit' . ($id ? ' (#' . $id . ')' : '') . '.', $id ? (int) $id : null];
    }

    /** Base for the other v4 endpoints, derived from the overridable broadcasts URL. */
    private static function base(array $cfg): string
    {
        $base = preg_replace('#/broadcasts/?$#', '', self::endpoint($cfg));
        return is_string($base) && $base !== '' ? $base : 'https://api.kit.com/v4';
    }

    /**
     * One Kit API call, with the decoded body handed back so callers can
     * read ids and states out of it.
     *
     * @return array{0:bool,1:string,2:array<string,mixed>}
     */
    private static function call(array $cfg, string $method, string $url, ?array $payload): array
    {
        // An empty PHP array encodes as [], which Kit rejects where it wants
        // an object. The tag endpoint is documented as taking exactly {}.
        $body = $payload === null
            ? null
            : json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES);

        [$code, $raw, $err] = self::http($method, $url, trim((string) $cfg['api_key']), $body);

        if ($err !== '') {
            self::$lastError = 'Could not reach Kit: ' . $err;
            return [false, self::$lastError, []];
        }
        if ($code >= 400) {
            self::$lastError = 'Kit returned HTTP ' . $code . ': ' . self::errorText($raw);
            return [false, self::$lastError, []];
        }

        self::$lastError = '';
        $json = json_decode((string) $raw, true);
        return [true, 'OK', is_array($json) ? $json : []];
    }

    /**
     * Put an address on the list. Kit's create endpoint is an upsert, so
     * calling this twice for the same person is harmless.
     *
     * It CANNOT revive someone who has unsubscribed: Kit does not allow the
     * subscriber state to be set through the API at all. That is correct
     * behaviour rather than a limitation to code around -- re-adding them
     * would be subscribing someone who has said no.
     *
     * @return array{0:bool,1:string,2:?int} [ok, message, subscriber id]
     */
    public static function subscribe(array $cfg, string $email, string $firstName = ''): array
    {
        $email = trim($email);
        if ($email === '') {
            self::$lastError = 'No email address to subscribe.';
            return [false, self::$lastError, null];
        }

        $payload = ['email_address' => $email, 'state' => 'active'];
        if (trim($firstName) !== '') {
            $payload['first_name'] = trim($firstName);
        }

        [$ok, $msg, $json] = self::call($cfg, 'POST', self::base($cfg) . '/subscribers', $payload);
        if (!$ok) {
            return [false, $msg, null];
        }

        $id    = isset($json['subscriber']['id']) ? (int) $json['subscriber']['id'] : null;
        $state = (string) ($json['subscriber']['state'] ?? '');

        // Tagging is a second call and needs the id. A tag failure is worth
        // saying out loud but does not undo the subscribe.
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($id !== null && $tag > 0) {
            [$tok, $tmsg] = self::call(
                $cfg,
                'POST',
                self::base($cfg) . '/tags/' . $tag . '/subscribers/' . $id,
                []
            );
            if (!$tok) {
                return [true, 'Subscribed, but tagging failed: ' . $tmsg, $id];
            }
        }

        if ($state !== '' && $state !== 'active') {
            return [true, 'Kit holds this address as "' . $state . '" — on the list, but not receiving email.', $id];
        }
        return [true, 'Subscribed to Kit.', $id];
    }

    /**
     * Look someone up by address, in any state. status=all matters: the
     * default is active only, so a cancelled subscriber would read as absent
     * and we would report "not on the list" to someone who is on it.
     *
     * @return array{0:bool,1:string,2:?array{id:int,state:string}}
     */
    public static function findSubscriber(array $cfg, string $email): array
    {
        $email = trim($email);
        $url = self::base($cfg) . '/subscribers?status=all&email_address=' . rawurlencode($email);

        [$ok, $msg, $json] = self::call($cfg, 'GET', $url, null);
        if (!$ok) {
            return [false, $msg, null];
        }

        $rows = is_array($json['subscribers'] ?? null) ? $json['subscribers'] : [];
        foreach ($rows as $r) {
            if (is_array($r) && strcasecmp((string) ($r['email_address'] ?? ''), $email) === 0) {
                return [true, 'Found.', [
                    'id'    => (int) ($r['id'] ?? 0),
                    'state' => (string) ($r['state'] ?? ''),
                ]];
            }
        }
        return [true, 'Not on the Kit list.', null];
    }

    /**
     * Every tag on the account, with its id.
     *
     * Kit's own interface does not show tag IDs anywhere obvious, and the
     * tag ID is what pause depends on, so the admin page looks them up
     * rather than sending anyone hunting through URLs.
     *
     * @return array{0:bool,1:string,2:array<int,array{id:int,name:string}>}
     */
    public static function tags(array $cfg): array
    {
        [$ok, $msg, $json] = self::call($cfg, 'GET', self::base($cfg) . '/tags', null);
        if (!$ok) {
            return [false, $msg, []];
        }

        $out = [];
        foreach ((is_array($json['tags'] ?? null) ? $json['tags'] : []) as $t) {
            if (is_array($t) && isset($t['id'])) {
                $out[] = ['id' => (int) $t['id'], 'name' => (string) ($t['name'] ?? '')];
            }
        }
        return [true, count($out) . ' tag' . (count($out) === 1 ? '' : 's') . ' found.', $out];
    }

    /**
     * Can a pause even work on this account?
     *
     * Only if broadcasts are targeted at a tag. With no tag configured the
     * broadcast goes to the whole list, so removing someone's tag would
     * change nothing and the "paused" state would be a lie.
     */
    public static function canPause(array $cfg): bool
    {
        return self::hasKey($cfg) && (int) ($cfg['tag_id'] ?? 0) > 0;
    }

    /**
     * Add or remove the list tag for one address.
     *
     * This is the ONLY reversible lever the Kit API offers. Subscriber state
     * cannot be set through the API at all, so a pause has to be built out
     * of tag membership rather than out of active/cancelled.
     *
     * @return array{0:bool,1:string}
     */
    public static function setTag(array $cfg, string $email, bool $on): array
    {
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($tag <= 0) {
            return [false, 'No Kit tag is configured, so there is nothing to pause.'];
        }

        [$ok, $msg, $sub] = self::findSubscriber($cfg, $email);
        if (!$ok) {
            return [false, $msg];
        }
        if ($sub === null) {
            return [false, 'Not on the Kit list.'];
        }

        [$ok2, $msg2] = self::call(
            $cfg,
            $on ? 'POST' : 'DELETE',
            self::base($cfg) . '/tags/' . $tag . '/subscribers/' . $sub['id'],
            $on ? [] : null
        );
        return $ok2 ? [true, $on ? 'Emails resumed.' : 'Emails paused.'] : [false, $msg2];
    }

    /**
     * Take someone off the list.
     *
     * Deliberately one-way. Kit documents this as consent-revoking, and
     * there is no API call anywhere that returns a cancelled subscriber to
     * active, so nothing in this codebase can put them back.
     *
     * @return array{0:bool,1:string}
     */
    public static function unsubscribe(array $cfg, string $email): array
    {
        [$ok, $msg, $sub] = self::findSubscriber($cfg, $email);
        if (!$ok) {
            return [false, $msg];
        }
        // Not on the list is the outcome they asked for, so it is a success.
        if ($sub === null) {
            return [true, 'Not on the Kit list — nothing to unsubscribe.'];
        }
        if ($sub['state'] === 'cancelled') {
            return [true, 'Already unsubscribed at Kit.'];
        }

        [$ok2, $msg2] = self::call(
            $cfg,
            'POST',
            self::base($cfg) . '/subscribers/' . $sub['id'] . '/unsubscribe',
            []
        );
        return $ok2 ? [true, 'Unsubscribed at Kit.'] : [false, $msg2];
    }

    /**
     * @return array{0:int,1:string,2:string} [http code, body, transport error]
     */
    private static function http(string $method, string $url, string $key, ?string $body): array
    {
        $ch = curl_init($url);
        $headers = ['X-Kit-Api-Key: ' . $key, 'Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        return [$code, $raw === false ? '' : (string) $raw, $raw === false ? ($err ?: 'unknown cURL error') : ''];
    }

    /** Pull something readable out of a Kit error body. */
    private static function errorText(string $raw): string
    {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            if (!empty($json['errors']) && is_array($json['errors'])) {
                return implode('; ', array_map('strval', $json['errors']));
            }
            foreach (['error', 'message'] as $k) {
                if (!empty($json[$k]) && is_string($json[$k])) {
                    return $json[$k];
                }
            }
        }
        $raw = trim($raw);
        return $raw === '' ? '(empty response)' : mb_substr($raw, 0, 300);
    }

    private static function subject(array $cfg, int $n): string
    {
        $tpl = trim((string) ($cfg['subject'] ?? ''));
        if ($tpl === '') {
            $tpl = '{count} new card {deals} worth a look';
        }
        return strtr($tpl, [
            '{count}' => (string) $n,
            '{deals}' => $n === 1 ? 'deal' : 'deals',
            '{date}'  => date('M j'),
        ]);
    }

    /** @param array<int,array<string,mixed>> $display */
    private static function previewText(array $display): string
    {
        $title = trim((string) ($display[0]['card'] ?? ''));
        if ($title === '') {
            return 'Fresh picks from the SportCard101 scanner.';
        }
        return mb_substr($title, 0, 140);
    }

    /**
     * Reuses the alert email's own HTML so the broadcast looks like the alert.
     *
     * @param array<int,array<string,mixed>> $display
     */
    private static function content(array $cfg, array $display): string
    {
        $html = DealAlerts::emailHtmlFromDisplay($display, (bool) ($cfg['gate_links'] ?? true));

        // Kit refuses to SEND a broadcast whose body has no unsubscribe link.
        // A Classic template adds one itself; a Starting point template does
        // not, because there the body IS the whole email. Appending only when
        // the tags are absent keeps both cases sendable without doubling up.
        if (($cfg['append_unsubscribe'] ?? true) && !str_contains($html, '{{ unsubscribe_url }}')) {
            $html .= '<p style="font:12px -apple-system,Segoe UI,Roboto,sans-serif;color:#6b7280;'
                   . 'text-align:center;margin:28px 0 0">'
                   . '<a href="{{ unsubscribe_url }}" style="color:#6b7280">Unsubscribe</a><br>{{ address }}'
                   . '</p>';
        }
        return $html;
    }

    /**
     * Kit takes one filter group only. With no tag configured we send null,
     * which Kit documents as "all of your subscribers".
     */
    private static function filter(array $cfg): ?array
    {
        $tag = (int) ($cfg['tag_id'] ?? 0);
        if ($tag <= 0) {
            return null;
        }
        return [['all' => [['type' => 'tag', 'ids' => [$tag]]], 'any' => null, 'none' => null]];
    }
}
