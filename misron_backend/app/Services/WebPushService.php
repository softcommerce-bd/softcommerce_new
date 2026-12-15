<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Web Push without extra packages: a VAPID-signed push with no payload. The browser wakes the service worker
 * (public/admin-push-sw.js), which asks the server for the newest order notification and shows it, so the phone gets the
 * notification even when the admin page is closed. The VAPID key pair is made once and kept in business_settings.
 */
class WebPushService
{
    private const PUBLIC = 'webpush_vapid_public';
    private const PRIVATE = 'webpush_vapid_private';

    public static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** @return array{public: string, private: string} public = base64url uncompressed P-256 point, private = PEM */
    public function keys(): array
    {
        $rows = DB::table('business_settings')->whereIn('type', [self::PUBLIC, self::PRIVATE])->pluck('value', 'type');
        if (!empty($rows[self::PUBLIC]) && !empty($rows[self::PRIVATE])) {
            return ['public' => $rows[self::PUBLIC], 'private' => $rows[self::PRIVATE]];
        }

        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$key) {
            throw new \RuntimeException('OpenSSL could not create an EC key (prime256v1).');
        }
        openssl_pkey_export($key, $pem);
        $ec = openssl_pkey_get_details($key)['ec'];
        $public = self::b64("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));

        foreach ([self::PUBLIC => $public, self::PRIVATE => $pem] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }
        \Illuminate\Support\Facades\Cache::forget('business_settings');

        return ['public' => $public, 'private' => $pem];
    }

    /** ES256 JWT for one push service origin. */
    public function jwt(string $audience, ?int $expires = null): string
    {
        $keys = $this->keys();
        $head = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64(json_encode(['aud' => $audience, 'exp' => $expires ?? time() + 12 * 3600, 'sub' => $this->subject()]));
        openssl_sign($head . '.' . $claims, $der, $keys['private'], OPENSSL_ALGO_SHA256);

        return $head . '.' . $claims . '.' . self::b64($this->derToRaw($der));
    }

    /** OpenSSL gives an ASN.1 DER signature; JWT wants r||s as two 32-byte numbers. */
    private function derToRaw(string $der): string
    {
        $pos = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7f) : 0);
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $parts[] = str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }

        return $parts[0] . $parts[1];
    }

    private function subject(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return 'mailto:admin@' . $host;
    }

    public function sendTo(array $userIds): int
    {
        $subs = DB::table('push_subscriptions')->whereIn('user_id', $userIds)->get();
        $sent = 0;
        foreach ($subs as $sub) {
            $sent += $this->push($sub) ? 1 : 0;
        }

        return $sent;
    }

    private function push(object $sub): bool
    {
        try {
            $parts = parse_url($sub->endpoint);
            $audience = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $response = Http::timeout(4)->withHeaders([
                'Authorization' => 'vapid t=' . $this->jwt($audience) . ', k=' . $this->keys()['public'],
                'TTL' => '3600',
                'Urgency' => 'high',
                'Content-Length' => '0',
            ])->withBody('', 'application/octet-stream')->post($sub->endpoint);

            if (in_array($response->status(), [404, 410], true)) {
                DB::table('push_subscriptions')->where('id', $sub->id)->delete(); // the phone/browser unsubscribed
                return false;
            }

            return $response->successful();
        } catch (\Throwable $e) {
            Log::info('Web push failed: ' . $e->getMessage());

            return false;
        }
    }
}
