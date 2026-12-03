<?php

declare(strict_types=1);

namespace App\Modules\Servers\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class EnrollAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The token decides.
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'public_key' => ['required', 'string', 'max:255'],
            'signature' => ['required', 'string', 'max:255'],
            'agent_version' => ['required', 'string', 'max:50'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'arch' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && ! $this->hasValidSignature()) {
                    $validator->errors()->add('signature', 'The signature is not valid.');
                }
            },
        ];
    }

    /**
     * Shows that the agent has the private key that belongs to the public one.
     */
    private function hasValidSignature(): bool
    {
        $publicKey = $this->string('public_key')->value();
        $key = base64_decode($publicKey, true);
        $signature = base64_decode($this->string('signature')->value(), true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached(
                $signature,
                "helix-agent-enroll-v1\n{$this->string('token')}\n{$publicKey}",
                $key,
            );
    }
}
