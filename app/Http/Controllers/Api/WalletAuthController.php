<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\ReferralService;
use App\Support\Base58;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WalletAuthController extends Controller
{
    private const NONCE_TTL_SECONDS = 300;

    /** A solo-only account created with one tap, so anyone can play before connecting a wallet. */
    public function guest(): JsonResponse
    {
        $user = new User;
        $user->name = 'Guest';
        $user->username = $this->freeUsername('guest');
        $user->is_guest = true;
        $user->save();
        $user->refresh();

        return $this->session($user, 201);
    }

    /** Step 1: the server issues a one-time message for this address to sign. */
    public function nonce(Request $request): JsonResponse
    {
        $address = $this->validAddress((string) $request->input('address'));

        $nonce = Str::random(32);
        $message = $this->message($address, $nonce);
        Cache::put('wallet-nonce:'.$nonce, $address, self::NONCE_TTL_SECONDS);

        return response()->json(['nonce' => $nonce, 'message' => $message]);
    }

    /** Step 2: the signature proves the wallet's owner is the one signing in. */
    public function verify(Request $request): JsonResponse
    {
        $address = $this->validAddress((string) $request->input('address'));
        $nonce = (string) $request->input('nonce');
        $signature = base64_decode((string) $request->input('signature'), true);

        // pull() makes the nonce single use, so a captured signature cannot be replayed.
        $stored = Cache::pull('wallet-nonce:'.$nonce);
        if (! $stored || ! hash_equals($stored, $address)) {
            throw ValidationException::withMessages(['nonce' => ['This sign-in request expired. Try connecting again.']]);
        }

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $this->message($address, $nonce), Base58::decode($address))) {
            throw ValidationException::withMessages(['signature' => ['The signature did not match this wallet.']]);
        }

        $existing = User::where('wallet_address', $address)->first();
        // A friend's invite code, only used when this sign-in creates the account.
        $referralCode = is_string($request->input('ref')) ? substr($request->input('ref'), 0, 16) : null;
        // Optional bearer token: a guest who connects keeps their solo progress.
        $current = $request->user('sanctum');

        if ($existing) {
            $user = $existing;
        } elseif ($current && $current->is_guest) {
            $current->wallet_address = $address;
            $current->is_guest = false;
            $current->name = $this->shortAddress($address);
            // A name the player picked comes with them; only a generated one is replaced.
            if (! $current->username || preg_match('/^guest_[a-z0-9]{5}$/', $current->username)) {
                $current->username = $this->freeUsername(strtolower(substr($address, 0, 4)));
            }
            $current->save();
            $user = $current;
            app(ReferralService::class)->attach($user, $referralCode);
        } else {
            $user = new User;
            $user->name = $this->shortAddress($address);
            $user->username = $this->freeUsername(strtolower(substr($address, 0, 4)));
            $user->wallet_address = $address;
            $user->save();
            app(ReferralService::class)->attach($user, $referralCode);
        }

        // Admins are named by wallet in the environment, never by anything a client sends.
        // This only grants; `php artisan admin:make <wallet> --revoke` removes (and the env entry must go too).
        if (! $user->is_admin && in_array($address, config('game.admin_wallets'), true)) {
            $user->is_admin = true;
            $user->save();
        }

        return $this->session($user->refresh(), 200);
    }

    private function session(User $user, int $status): JsonResponse
    {
        return response()->json([
            'user' => new UserResource($user),
            'token' => $user->createToken('spa', ['*'], now()->addDays((int) config('game.session_days')))->plainTextToken,
        ], $status);
    }

    /** The exact text the wallet shows and signs. The client signs what the server returns. */
    private function message(string $address, string $nonce): string
    {
        return config('app.name', 'wikkiRush')." sign-in\n\nWallet: {$address}\nNonce: {$nonce}\n\nSigning is free and does not move any funds.";
    }

    private function validAddress(string $address): string
    {
        try {
            $ok = preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address) === 1
                && strlen(Base58::decode($address)) === 32;
        } catch (\InvalidArgumentException) {
            $ok = false;
        }

        if (! $ok) {
            throw ValidationException::withMessages(['address' => ['That is not a valid Solana wallet address.']]);
        }

        return $address;
    }

    private function shortAddress(string $address): string
    {
        return substr($address, 0, 4).'…'.substr($address, -4);
    }

    private function freeUsername(string $prefix): string
    {
        $prefix = preg_replace('/[^a-z0-9]/', '', strtolower($prefix)) ?: 'player';

        do {
            $candidate = $prefix.'_'.strtolower(Str::random(5));
        } while (User::where('username', $candidate)->exists());

        return $candidate;
    }
}
