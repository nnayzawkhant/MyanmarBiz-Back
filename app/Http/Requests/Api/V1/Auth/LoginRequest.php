<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\ValidationException;

class LoginRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $login = $this->input('login');

        if (! is_string($login)) {
            return;
        }

        $login = trim($login);
        $this->merge([
            'login' => filter_var($login, FILTER_VALIDATE_EMAIL)
                ? mb_strtolower($login)
                : preg_replace('/[\s()-]/', '', $login),
        ]);
    }

    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['sometimes', 'string', 'max:120'],
        ];
    }

    protected function passedValidation(): void
    {
        $login = $this->validated('login');
        $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL) !== false;
        $isPhone = preg_match('/^\+?[0-9]{6,20}$/', $login) === 1;

        if (! $isEmail && ! $isPhone) {
            throw ValidationException::withMessages([
                'login' => ['Enter a valid email address or phone number.'],
            ]);
        }
    }
}
