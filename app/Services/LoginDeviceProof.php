<?php

namespace App\Services;

use App\Models\AuthorizedLoginDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * A device signature is proof of browser possession only. A ticket is useful
 * only alongside a successful login to the same account in the same session.
 */
class LoginDeviceProof
{
    public const TICKET_SECONDS = 300;

    public function challenge(Request $request, string $purpose): string
    {
        return $this->issue($request, $purpose, true, 90);
    }

    /** Return a canonical public key only after verifying a fresh signature. */
    public function verify(Request $request, string $purpose): ?string
    {
        $public = $request->input('public_key');
        $signature = $request->input('signature');
        if (!is_string($public) || strlen($public) > 512 || !is_string($signature) || strlen($signature) > 360
            || !$this->consume($request, $purpose, $request->input('challenge'))) {
            return null;
        }

        $der = base64_decode($public, true);
        $bytes = base64_decode($signature, true);
        if (!$der || !$bytes || strlen($bytes) !== 256) {
            return null;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!$details || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] !== 2048
            || !hash_equals($details['key'], $pem)
            || openssl_verify($request->input('challenge'), $bytes, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        return $pem;
    }

    public function recognize(Request $request): ?string
    {
        $pem = $this->verify($request, 'recognize');
        $identifier = $request->input('identifier');
        if (!$pem || !is_string($identifier) || trim($identifier) === '' || strlen($identifier) > 255) {
            return null;
        }
        // An unregistered key can't be used to look up accounts.
        $devices = AuthorizedLoginDevice::where('key_id', hash('sha256', $pem));
        if (!$devices->exists()) {
            return null;
        }
        $user = User::findByIdentifierForRequest($request, $identifier);
        if (!$user || !$user->isActive()) {
            return null;
        }
        $id = $devices->where('user_id', $user->id)->value('id');
        return $id ? $this->issue($request, 'login', $id, self::TICKET_SECONDS) : null;
    }

    public function forLogin(Request $request, User $user): ?AuthorizedLoginDevice
    {
        $id = $this->consume($request, 'login', $request->input('device_ticket'));
        return $id ? AuthorizedLoginDevice::forAccount($user)->find($id) : null;
    }

    /** Check a ticket without using it up, so the sign-in that follows can still use it. */
    public function isRecognized(Request $request, User $user): bool
    {
        $nonce = $request->input('device_ticket');
        if (!is_string($nonce) || !preg_match('/\A[a-f0-9]{64}\z/', $nonce)) {
            return false;
        }
        $key = $this->key($request, 'login', $nonce);
        $id = Cache::has($key.':used') ? null : Cache::get($key);

        return $id && AuthorizedLoginDevice::forAccount($user)->find($id) !== null;
    }

    private function issue(Request $request, string $purpose, mixed $value, int $ttl): string
    {
        $nonce = bin2hex(random_bytes(32));
        Cache::put($this->key($request, $purpose, $nonce), $value, $ttl);
        return $nonce;
    }

    private function consume(Request $request, string $purpose, mixed $nonce): mixed
    {
        if (!is_string($nonce) || !preg_match('/\A[a-f0-9]{64}\z/', $nonce)) {
            return null;
        }
        $key = $this->key($request, $purpose, $nonce);
        // pull() alone isn't atomic on every cache driver.
        if (!Cache::has($key) || !Cache::add($key.':used', true, self::TICKET_SECONDS)) {
            return null;
        }
        return Cache::pull($key);
    }

    private function key(Request $request, string $purpose, string $nonce): string
    {
        $binding = $purpose === 'api' ? $request->bearerToken() : $request->session()->getId();
        return 'login-device:'.$purpose.':'.hash('sha256', $binding.'|'.$nonce);
    }
}
