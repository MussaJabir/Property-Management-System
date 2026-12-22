<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Models\User;
use App\Services\Kupanga\OwnerSignup;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Panel sign-in that ignores the letter case of the typed email.
 *
 * PostgreSQL compares strings case-sensitively and invited operators are
 * stored in lowercase, so "Jane@Example.com" would otherwise be rejected as
 * wrong credentials.
 *
 * On the operator panel a phone number works too: owners who signed up on
 * Kupanga Tanzania have no email and sign in with their verified phone.
 */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        if (! $this->acceptsPhone()) {
            return parent::getEmailFormComponent();
        }

        return TextInput::make('email')
            ->label(__('kupanga.login_email_or_phone'))
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $typed = trim((string) ($data['email'] ?? ''));

        if ($this->acceptsPhone() && ! str_contains($typed, '@')) {
            return [
                'type' => User::TYPE_OPERATOR,
                'phone' => OwnerSignup::normalisePhone($typed) ?? $typed,
                'password' => $data['password'],
            ];
        }

        $credentials = parent::getCredentialsFromFormData($data);
        $credentials['email'] = $this->storedEmailFor((string) $credentials['email']);

        return $credentials;
    }

    /** Phone sign-in is for the operator panel only (its users have phones). */
    protected function acceptsPhone(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'operator';
    }

    /**
     * Resolve the typed email to the exact value on record. Falls back to the
     * typed value when there is no match, or when the match is ambiguous.
     */
    protected function storedEmailFor(string $typed): string
    {
        $typed = trim($typed);
        $provider = Filament::auth()->getProvider(); /** @phpstan-ignore-line */
        if (! $provider instanceof EloquentUserProvider) {
            return $typed;
        }

        $matches = $provider->createModel()->newQuery()
            ->whereRaw('LOWER(email) = ?', [Str::lower($typed)])
            ->limit(2)
            ->pluck('email');

        if ($matches->contains($typed)) {
            return $typed;
        }

        return $matches->count() === 1 ? (string) $matches->first() : $typed;
    }
}
