<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class MobileGoogleIdentity
{
    public function email(string $idToken): ?string
    {
        try {
            $response = Http::connectTimeout(3)->timeout(5)->get('https://www.googleapis.com/oauth2/v3/certs');
        } catch (ConnectionException $exception) {
            throw new \RuntimeException('Google certificate service is unavailable.', 0, $exception);
        }
        if (! $response->successful() || ! is_array($response->json('keys'))) {
            throw new \RuntimeException('Google certificate service is unavailable.');
        }
        try {
            $keys = JWK::parseKeySet($response->json(), 'RS256');
        } catch (\LogicException|\UnexpectedValueException $exception) {
            throw new \RuntimeException('Google certificate response is invalid.', 0, $exception);
        }
        try {
            $claims = (array) JWT::decode($idToken, $keys);
        } catch (\LogicException|\UnexpectedValueException $exception) {
            return null;
        }
        if (($claims['aud'] ?? null) !== config('attendance.mobile.google_client_id')
            || ! in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            || ($claims['email_verified'] ?? false) !== true
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= time()) {
            return null;
        }

        $email = is_string($claims['email'] ?? null) ? mb_strtolower(trim($claims['email'])) : '';
        if (strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        // Google only attests current mailbox ownership for Gmail and Workspace.
        $workspace = is_string($claims['hd'] ?? null) && $claims['hd'] !== '';

        return str_ends_with($email, '@gmail.com') || $workspace ? $email : null;
    }
}
