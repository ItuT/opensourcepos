<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Libraries;

/**
 * Outcome of one call to the clinic API.
 *
 * The distinction that matters to callers is not success/failure but whether
 * a failure is worth trying again: a sale that could not be delivered because
 * the network was down must be retried, one the clinic refused must not be.
 */
final class ClinicResponse
{
    /**
     * @param int        $status HTTP status, or 0 when no response was received.
     * @param array|null $body   Decoded JSON body, when there was one.
     * @param string     $error  Transport-level failure description, if any.
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $body = null,
        public readonly string $error = '',
    ) {
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * True when the same request may succeed later without anything about it
     * changing: no response at all, the clinic being unavailable or busy, or
     * the key being refused — a rejected key is a configuration problem that
     * someone fixes in settings, after which the queued sale must still go.
     */
    public function isRetryable(): bool
    {
        if ($this->ok()) {
            return false;
        }

        return $this->status === 0
            || $this->status >= 500
            || in_array($this->status, [401, 403, 408, 425, 429], true);
    }

    public function isAuthFailure(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    public function errorCode(): string
    {
        $code = $this->body['error']['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * A short description safe to store and show to staff.
     */
    public function describe(): string
    {
        if ($this->ok()) {
            return '';
        }

        if ($this->status === 0) {
            return 'No response from the clinic system' . ($this->error !== '' ? ': ' . $this->error : '');
        }

        if ($this->isAuthFailure()) {
            return "The clinic system refused the integration key (HTTP {$this->status})";
        }

        $message = $this->body['error']['message'] ?? ($this->body['message'] ?? '');
        $message = is_string($message) ? $message : '';

        return trim("HTTP {$this->status} " . mb_substr($message, 0, 300));
    }
}
