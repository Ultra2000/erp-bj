<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Auth\Login as BaseLogin;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getHomeUrl());
        }

        $this->form->fill();
    }

    protected function throwFailureValidationException(): never
    {
        // Dit seulement à qui connaît le mot de passe : un inconnu n'apprend rien sur le compte
        $user = User::where('email', $this->data['email'] ?? '')->first();
        if ($user && ($user->is_active === false || $user->isSuspended()) && Hash::check($this->data['password'] ?? '', $user->password)) {
            throw ValidationException::withMessages([
                'data.email' => $user->is_active === false
                    ? 'Ce compte est désactivé. Adressez-vous à votre responsable.'
                    : 'L’accès de votre entreprise est suspendu. Contactez FRECORP.',
            ]);
        }

        parent::throwFailureValidationException();
    }
}
