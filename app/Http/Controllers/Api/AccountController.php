<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Player name, password reset and email confirmation. */
class AccountController extends Controller
{
    // Names that could pass for staff, with or without a number on the end.
    private const RESERVED = '/^(admin|administrator|mod|moderator|owner|staff|support|official|system|wikkirush)[_-]*[0-9]*$/';

    /** Changes the name other players see. Guests can do this too. */
    public function updateProfile(Request $request): UserResource
    {
        $user = $request->user();

        // Usernames are case-insensitive: store and compare in lowercase, as at sign-up.
        $request->merge(['username' => strtolower(trim((string) $request->input('username')))]);

        // Saving the name you already have is always fine, even a generated guest_ one.
        if ($request->input('username') === $user->username) {
            return new UserResource($user);
        }

        $data = $request->validate([
            'username' => [
                'required', 'string', 'alpha_dash:ascii', 'min:3', 'max:20',
                'not_regex:/^guest([_-]|$)/', // kept for generated names, so a chosen name is never mistaken for one
                'not_regex:'.self::RESERVED,
                Rule::unique('users', 'username')->ignore($user->id),
            ],
        ], [
            'username.required' => 'Enter a name.',
            'username.alpha_dash' => 'Use only letters, numbers, - and _.',
            'username.min' => 'Use at least 3 characters.',
            'username.max' => 'Use 20 characters or fewer.',
            'username.not_regex' => 'That name is reserved. Try another.',
            'username.unique' => 'That name is taken. Try another.',
        ]);

        try {
            $user->update(['username' => $data['username']]);
        } catch (UniqueConstraintViolationException) {
            // Someone else saved the same name between the check and the write.
            throw ValidationException::withMessages(['username' => ['That name is taken. Try another.']]);
        }

        return new UserResource($user);
    }

    /** Always answers the same way, so nobody can use this to find out who has an account. */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        try {
            Password::sendResetLink(['email' => $data['email']]);
        } catch (\Throwable $e) {
            report($e); // mail trouble must not reveal whether the account exists
        }

        return response()->json(['message' => 'If that email has an account, a reset link is on its way.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::min(8)],
        ]);

        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password])->save(); // the model hashes it
            $user->tokens()->delete();                           // sign out everywhere
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => ['This reset link is invalid or has expired. Ask for a new one.'],
            ]);
        }

        return response()->json(['message' => 'Password changed. You can sign in now.']);
    }

    /** Opened from the link in the email, so it is a signed URL, not a token call. */
    public function verifyEmail(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);

        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return redirect(rtrim((string) config('game.frontend_url'), '/').'/?verified=1');
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already confirmed.']);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'Confirmation email sent. Check your inbox.']);
    }
}
