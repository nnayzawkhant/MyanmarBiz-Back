<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Http\Requests\Api\BaseApiRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProfileRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if (array_key_exists('email', $this->all())) {
            $email = $this->input('email');
            $normalized['email'] = is_string($email) ? mb_strtolower(trim($email)) : $email;
        }

        if (array_key_exists('phone', $this->all())) {
            $phone = $this->input('phone');
            $normalized['phone'] = is_string($phone) ? preg_replace('/[\s()-]/', '', trim($phone)) : $phone;
        }

        $this->merge($normalized);
    }

    public function rules(): array
    {
        $user = $this->user();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email:rfc',
                'max:254',
                Rule::unique('users', 'email')->ignore($user),
            ],
            'phone' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/^\+?[0-9]{6,20}$/',
                Rule::unique('users', 'phone')->ignore($user),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! array_intersect(['name', 'email', 'phone'], array_keys($this->all()))) {
                    $validator->errors()->add('profile', 'At least one profile field must be provided.');
                }
            },
        ];
    }
}
