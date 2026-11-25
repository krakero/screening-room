<?php

use App\Support\IntegrationSettings;
use App\Support\Tailscale;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tailscale settings')] class extends Component
{
    public string $hostname = '';

    public string $authKey = '';

    public bool $waitingForLogin = false;

    /** @var array{state: string, auth_url: ?string, hostname: ?string, dns_name: ?string, ip: ?string, tailnet: ?string, peers: array<int, array{name: string, dns_name: string, ip: ?string, online: bool}>}|null */
    public ?array $status = null;

    public string $qrCodeSvg = '';

    public function mount(IntegrationSettings $settings, Tailscale $tailscale): void
    {
        $this->hostname = (string) $settings->get('tailscale.hostname', Tailscale::DEFAULT_HOSTNAME);
        $this->refreshStatus($settings, $tailscale);
    }

    public function refreshStatus(IntegrationSettings $settings, Tailscale $tailscale): void
    {
        $this->status = $tailscale->status();

        $loginUrl = $this->status['auth_url'] ?? null;
        $this->qrCodeSvg = $loginUrl ? $tailscale->qrCodeSvg($loginUrl) : '';

        if ($this->connected()) {
            $this->waitingForLogin = false;
            $settings->set('tailscale.connected', true);
        }
    }

    public function connectWithAuthKey(IntegrationSettings $settings, Tailscale $tailscale): void
    {
        $this->validate([
            'hostname' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{0,62}$/i'],
            'authKey' => ['required', 'string'],
        ]);

        $settings->set('tailscale.hostname', $this->hostname);

        $ok = $tailscale->connectWithAuthKey($this->authKey, $this->hostname);
        $this->authKey = '';
        $this->refreshStatus($settings, $tailscale);

        Flux::toast(
            variant: $ok ? 'success' : 'danger',
            text: $ok ? __('Connected to Tailscale.') : __('Tailscale rejected the auth key.'),
        );
    }

    public function signIn(IntegrationSettings $settings, Tailscale $tailscale): void
    {
        $this->validate(['hostname' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{0,62}$/i']]);

        $settings->set('tailscale.hostname', $this->hostname);

        $tailscale->startInteractiveLogin($this->hostname);
        $this->waitingForLogin = true;
    }

    public function disconnect(IntegrationSettings $settings, Tailscale $tailscale): void
    {
        $tailscale->logout();
        $settings->forget('tailscale.connected');
        $this->waitingForLogin = false;
        $this->refreshStatus($settings, $tailscale);

        Flux::toast(variant: 'success', text: __('Disconnected from Tailscale.'));
    }

    private function connected(): bool
    {
        return ($this->status['state'] ?? null) === 'Running';
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Tailscale settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Tailscale')" :subheading="__('Reach servers on your home network from a hosted install')">
        <div class="space-y-6" @if ($waitingForLogin || filled($status['auth_url'] ?? null)) wire:poll.2s="refreshStatus" @endif>
            <flux:text>
                {{ __('Screening Room joins your tailnet as its own device. Only requests from integrations with "Route through Tailscale" turned on use it; the server it runs on and its other apps stay off your tailnet.') }}
            </flux:text>

            @if ($status === null)
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Tailscale isn\'t running')">
                    <flux:callout.text>{{ __('The Tailscale daemon ships with the Docker image. It isn\'t available in this environment.') }}</flux:callout.text>
                </flux:callout>
            @elseif ($status['state'] === 'Running')
                <div class="space-y-3 rounded-lg border border-line p-4">
                    <div class="flex items-center gap-2">
                        <x-settings.status-dot :configured="true" />
                        <flux:text class="font-medium text-ink">{{ __('Connected') }}</flux:text>
                    </div>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-ink-subtle">{{ __('Tailnet') }}</dt>
                        <dd class="text-ink">{{ $status['tailnet'] ?? '—' }}</dd>
                        <dt class="text-ink-subtle">{{ __('This device') }}</dt>
                        <dd class="text-ink">{{ $status['dns_name'] ?? $status['hostname'] }}</dd>
                        <dt class="text-ink-subtle">{{ __('Tailscale IP') }}</dt>
                        <dd class="font-mono text-ink">{{ $status['ip'] ?? '—' }}</dd>
                    </dl>
                </div>

                @if ($status['peers'])
                    <div class="space-y-2">
                        <flux:heading size="sm">{{ __('Devices this install can see') }}</flux:heading>
                        <ul class="divide-y divide-line rounded-lg border border-line text-sm">
                            @foreach ($status['peers'] as $peer)
                                <li class="flex items-center gap-3 px-3 py-2">
                                    <x-settings.status-dot :configured="$peer['online']" />
                                    <span class="min-w-0 flex-1 truncate text-ink">{{ $peer['name'] }}</span>
                                    <span class="font-mono text-ink-subtle">{{ $peer['ip'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <flux:text size="sm" variant="subtle">{{ __('Use a device\'s IP or MagicDNS name as an integration\'s server URL. Your Tailscale access controls decide which ones this install can actually reach.') }}</flux:text>
                    </div>
                @endif

                <flux:button variant="danger" wire:click="disconnect" wire:confirm="{{ __('Disconnect from Tailscale? Integrations routed through it will stop working.') }}">{{ __('Disconnect') }}</flux:button>
            @elseif ($status['auth_url'])
                <div class="space-y-4 rounded-lg border border-line p-4">
                    <flux:text>{{ __('Open this link, or scan the code with your phone, and sign in to Tailscale to add this device.') }}</flux:text>
                    <div class="flex justify-center">
                        <div class="rounded bg-white p-3">{!! $qrCodeSvg !!}</div>
                    </div>
                    <flux:link :href="$status['auth_url']" target="_blank" class="block break-all text-sm">{{ $status['auth_url'] }}</flux:link>
                    <flux:text size="sm" variant="subtle" class="inline-flex items-center gap-2">
                        <flux:icon.loading variant="micro" />
                        {{ __('Waiting for you to sign in…') }}
                    </flux:text>
                    <flux:button size="sm" variant="ghost" wire:click="disconnect">{{ __('Cancel') }}</flux:button>
                </div>
            @elseif ($waitingForLogin)
                <flux:text class="inline-flex items-center gap-2">
                    <flux:icon.loading variant="micro" />
                    {{ __('Getting a sign-in link from Tailscale…') }}
                </flux:text>
            @else
                <flux:input wire:model="hostname" :label="__('Device name')" :description="__('How this install appears in your tailnet.')" />

                <div class="space-y-3">
                    <flux:heading size="sm">{{ __('Sign in') }}</flux:heading>
                    <flux:text size="sm" variant="subtle">{{ __('Get a sign-in link and approve this device from your Tailscale account.') }}</flux:text>
                    <flux:button variant="primary" wire:click="signIn">{{ __('Sign in with Tailscale') }}</flux:button>
                </div>

                <flux:separator :text="__('or')" />

                <form wire:submit="connectWithAuthKey" class="space-y-3">
                    <x-settings.masked-input wire:model="authKey" :label="__('Auth key')" :description="__('Tailscale admin console → Settings → Keys. Tag it (e.g. tag:screening-room) to limit what it can reach with access controls.')" />
                    <flux:button type="submit">{{ __('Connect with auth key') }}</flux:button>
                </form>
            @endif
        </div>
    </x-pages::settings.layout>
</section>
