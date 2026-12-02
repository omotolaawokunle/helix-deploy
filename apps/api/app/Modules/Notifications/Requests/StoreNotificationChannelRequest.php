<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Requests;

use App\Modules\Notifications\DTOs\NotificationChannelDTO;
use App\Modules\Notifications\Enums\NotificationChannelType;
use App\Modules\Notifications\Enums\NotificationEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating and editing send the whole channel, so both use these rules.
 */
final class StoreNotificationChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::enum(NotificationChannelType::class)],
            'recipients' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'string', 'email', 'max:254', 'distinct:ignore_case'],
            'events' => ['required', 'array', 'list', 'min:1'],
            'events.*' => ['required', 'string', 'distinct', Rule::enum(NotificationEvent::class)],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'recipients.required' => 'Add at least one email address.',
            'recipients.max' => 'A channel can have at most 20 email addresses.',
            'recipients.*.email' => ':input is not a valid email address.',
            'recipients.*.distinct' => ':input is listed more than once.',
            'events.required' => 'Choose at least one event.',
        ];
    }

    public function toDto(): NotificationChannelDTO
    {
        return new NotificationChannelDTO(
            name: (string) $this->validated('name'),
            type: NotificationChannelType::from((string) $this->validated('type')),
            recipients: array_values($this->validated('recipients')),
            events: array_values($this->validated('events')),
            enabled: (bool) $this->validated('enabled', true),
        );
    }
}
