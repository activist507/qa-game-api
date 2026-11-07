<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;

/**
 * The stock reset email links to a Laravel web route that does not exist in an
 * API-only app. This one links to the React app's reset page instead.
 */
class ResetPasswordLink extends ResetPassword
{
    protected function resetUrl($notifiable): string
    {
        $base = rtrim((string) config('game.frontend_url'), '/');

        return $base.'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }
}
