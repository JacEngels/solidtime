<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Illuminate\Support\Arr;

class InternalApiResponse
{
    /**
     * @param  array<string, mixed>|null  $body
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $body,
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->body ?? $default;
        }

        return Arr::get($this->body ?? [], $key, $default);
    }

    /**
     * Human (and LLM) readable error message of a failed API call
     */
    public function errorMessage(): string
    {
        $message = match ($this->status) {
            401 => 'Not authenticated.',
            403 => 'You do not have permission to do this.',
            404 => 'Not found.',
            default => 'The request failed (HTTP '.$this->status.').',
        };
        $apiMessage = $this->json('message');
        // The generic messages of 403 and 404 responses are replaced by clearer ones
        $isGeneric = in_array($apiMessage, ['This action is unauthorized.', 'Not Found', 'Not found.'], true) || $this->status === 404;
        if (is_string($apiMessage) && $apiMessage !== '' && ! $isGeneric) {
            $message = $apiMessage;
        }
        $errors = $this->json('errors');
        if (is_array($errors) && $errors !== []) {
            $details = [];
            foreach ($errors as $field => $fieldErrors) {
                $details[] = $field.': '.implode(' ', Arr::wrap($fieldErrors));
            }
            $message .= ' '.implode(' ', $details);
        }

        return $message;
    }
}
