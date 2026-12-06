<?php

namespace App\Services\Notifications\Channels;

/** The HTTP request that sends one message: a POST with a JSON body. */
final class ChannelRequest
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $url,
        public readonly array $payload,
        public readonly array $headers = [],
    ) {}

    /** The JSON body. The signature of a webhook covers these exact bytes. */
    public function body(): string
    {
        return (string) json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
