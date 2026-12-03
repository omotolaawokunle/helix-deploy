<?php

declare(strict_types=1);

namespace App\Modules\Servers\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAgentInstallationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'allowRoot' => ['sometimes', 'boolean'],
        ];
    }
}
