<?php

namespace App\Support;

use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Process;

/**
 * Drives the tailscaled daemon bundled in the Docker image. It runs in userspace networking
 * mode, so only requests sent through its local HTTP proxy reach the tailnet; the host and
 * other containers never join it.
 */
class Tailscale
{
    public const DEFAULT_HOSTNAME = 'screening-room';

    /**
     * The daemon's status, or null when tailscale isn't installed or its daemon isn't running
     * (local development outside the Docker image).
     *
     * @return array{state: string, auth_url: ?string, hostname: ?string, dns_name: ?string, ip: ?string, tailnet: ?string, peers: array<int, array{name: string, dns_name: string, ip: ?string, online: bool}>}|null
     */
    public function status(): ?array
    {
        $result = Process::timeout(5)->run(['tailscale', 'status', '--json']);
        $status = json_decode($result->output(), true);

        if (! is_array($status) || ! isset($status['BackendState'])) {
            return null;
        }

        $peers = collect($status['Peer'] ?? [])
            ->map(fn (array $peer): array => [
                'name' => (string) ($peer['HostName'] ?? ''),
                'dns_name' => rtrim((string) ($peer['DNSName'] ?? ''), '.'),
                'ip' => $peer['TailscaleIPs'][0] ?? null,
                'online' => (bool) ($peer['Online'] ?? false),
            ])
            ->sortBy([['online', 'desc'], ['name', 'asc']])
            ->values()
            ->all();

        return [
            'state' => (string) $status['BackendState'],
            'auth_url' => filled($status['AuthURL'] ?? null) ? (string) $status['AuthURL'] : null,
            'hostname' => $status['Self']['HostName'] ?? null,
            'dns_name' => filled($status['Self']['DNSName'] ?? null) ? rtrim((string) $status['Self']['DNSName'], '.') : null,
            'ip' => $status['Self']['TailscaleIPs'][0] ?? null,
            'tailnet' => $status['CurrentTailnet']['Name'] ?? null,
            'peers' => $peers,
        ];
    }

    /**
     * Join the tailnet with an auth key. Blocks until tailscale reports the result.
     */
    public function connectWithAuthKey(string $authKey, string $hostname): bool
    {
        return Process::timeout(60)
            ->run([...$this->upCommand($hostname), '--auth-key='.$authKey])
            ->successful();
    }

    /**
     * Start an interactive login in the background. `tailscale up` blocks until someone opens
     * the login URL, so it is detached; the URL then shows up in status()['auth_url'].
     */
    public function startInteractiveLogin(string $hostname): void
    {
        $command = implode(' ', array_map('escapeshellarg', $this->upCommand($hostname)));

        Process::run(['sh', '-c', 'nohup '.$command.' >/dev/null 2>&1 &']);
    }

    public function logout(): void
    {
        Process::timeout(30)->run(['tailscale', 'logout']);
    }

    /**
     * Guzzle options that send a request through tailscaled's HTTP proxy, which resolves
     * MagicDNS names and reaches tailnet IPs and advertised subnet routes.
     *
     * @return array{proxy: string}
     */
    public static function proxyOptions(): array
    {
        return ['proxy' => (string) config('services.tailscale.proxy')];
    }

    public function qrCodeSvg(string $url): string
    {
        $svg = (new Writer(
            new ImageRenderer(
                new RendererStyle(192, 0, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(0, 0, 0))),
                new SvgImageBackEnd,
            ),
        ))->writeString($url);

        return trim(substr($svg, (int) strpos($svg, "\n") + 1));
    }

    /**
     * @return array<int, string>
     */
    private function upCommand(string $hostname): array
    {
        return ['tailscale', 'up', '--reset', '--accept-routes', '--hostname='.$hostname];
    }
}
