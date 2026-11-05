<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
namespace Erikwang2013\IndustrialProtocols\Alert;

class WebhookAlertChannel implements AlertChannelInterface
{
    public function __construct(
        private string $url,
        private int $timeout = 5,
    ) {
        if (!filter_var($this->url, FILTER_VALIDATE_URL) || !in_array(parse_url($this->url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new \InvalidArgumentException("Invalid webhook URL: {$this->url}");
        }
    }

    public function send(string $title, string $message, string $level = 'info'): void
    {
        $this->assertPublicHost();

        $payload = json_encode(['title' => $title, 'message' => $message, 'level' => $level, 'timestamp' => date('c')]);
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => $this->timeout,
            // shortcut: DNS rebinding between the host check and this request is still possible; pin the resolved IP if URLs are untrusted.
            'follow_location' => 0,
        ]]);
        $result = @file_get_contents($this->url, false, $ctx);
        if ($result === false) {
            throw new \RuntimeException("Webhook delivery failed: {$this->url}");
        }
    }

    private function assertPublicHost(): void
    {
        $host = parse_url($this->url, PHP_URL_HOST);
        $ips = is_string($host) && filter_var($host, FILTER_VALIDATE_IP) ? [$host] : [];
        if ($ips === [] && is_string($host) && $host !== '') {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
            }
            $ips = array_values(array_filter($ips));
        }
        if ($ips === []) {
            throw new \InvalidArgumentException("Webhook host cannot be resolved: {$this->url}");
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException("Webhook host must be public: {$this->url}");
            }
        }
    }
}
