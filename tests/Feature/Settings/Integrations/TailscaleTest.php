<?php

use App\Models\User;
use App\Services\Seerr\SeerrClient;
use App\Support\IntegrationSettings;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

/**
 * `tailscale status --json` output, trimmed to the fields the app reads.
 *
 * @param  array<string, mixed>  $overrides
 */
function tailscaleStatus(array $overrides = []): string
{
    return json_encode(array_replace([
        'BackendState' => 'NeedsLogin',
        'AuthURL' => '',
        'Self' => ['HostName' => 'screening-room', 'DNSName' => '', 'TailscaleIPs' => null],
        'CurrentTailnet' => null,
        'Peer' => null,
    ], $overrides));
}

function runningTailscaleStatus(): string
{
    return tailscaleStatus([
        'BackendState' => 'Running',
        'Self' => ['HostName' => 'screening-room', 'DNSName' => 'screening-room.tail1234.ts.net.', 'TailscaleIPs' => ['100.64.0.7', 'fd7a:115c:a1e0::7']],
        'CurrentTailnet' => ['Name' => 'home.example'],
        'Peer' => [
            'nodekey:a' => ['HostName' => 'old-laptop', 'DNSName' => 'old-laptop.tail1234.ts.net.', 'TailscaleIPs' => ['100.64.0.9'], 'Online' => false],
            'nodekey:b' => ['HostName' => 'seerr-box', 'DNSName' => 'seerr-box.tail1234.ts.net.', 'TailscaleIPs' => ['100.64.0.8'], 'Online' => true],
        ],
    ]);
}

test('guests are redirected to the login page', function () {
    $this->get(route('settings.integrations.tailscale'))->assertRedirect(route('login'));
});

test('the page explains when the tailscale daemon is not available', function () {
    Process::fake(["'tailscale' 'status' '--json'" => Process::result(errorOutput: 'tailscale: not found', exitCode: 127)]);
    $this->actingAs(User::factory()->create());

    $this->get(route('settings.integrations.tailscale'))
        ->assertOk()
        ->assertSee('Tailscale isn')
        ->assertDontSee('Sign in with Tailscale');
});

test('connecting with an auth key runs tailscale up with the chosen device name', function () {
    Process::fake([
        "'tailscale' 'up' *" => Process::result(),
        "'tailscale' 'status' '--json'" => Process::sequence()
            ->push(Process::result(tailscaleStatus()))
            ->push(Process::result(runningTailscaleStatus())),
    ]);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.integrations.tailscale')
        ->set('hostname', 'media-hub')
        ->set('authKey', 'tskey-auth-abc123')
        ->call('connectWithAuthKey')
        ->assertHasNoErrors()
        ->assertSet('authKey', '')
        ->assertSee('Connected')
        ->assertSee('100.64.0.7')
        ->assertSee('home.example');

    Process::assertRan(fn (PendingProcess $process) => $process->command === [
        'tailscale', 'up', '--reset', '--accept-routes', '--hostname=media-hub', '--auth-key=tskey-auth-abc123',
    ]);

    $settings = app(IntegrationSettings::class);
    expect($settings->get('tailscale.hostname'))->toBe('media-hub')
        ->and($settings->get('tailscale.connected'))->toBeTrue();
});

test('a device name tailscale would reject fails validation without running anything', function () {
    Process::fake(["'tailscale' 'status' '--json'" => Process::result(tailscaleStatus())]);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.integrations.tailscale')
        ->set('hostname', 'media hub; rm -rf /')
        ->set('authKey', 'tskey-auth-abc123')
        ->call('connectWithAuthKey')
        ->assertHasErrors('hostname');

    Process::assertDidntRun(fn (PendingProcess $process) => ($process->command[1] ?? null) === 'up');
});

test('signing in shows the login link and a qr code once tailscale reports it', function () {
    $loginUrl = 'https://login.tailscale.com/a/1a2b3c4d';

    Process::fake([
        "'sh' '-c' *" => Process::result(),
        "'tailscale' 'status' '--json'" => Process::sequence()
            ->push(Process::result(tailscaleStatus()))
            ->push(Process::result(tailscaleStatus(['AuthURL' => $loginUrl]))),
    ]);
    $this->actingAs(User::factory()->create());

    $component = Livewire::test('pages::settings.integrations.tailscale')
        ->call('signIn')
        ->assertSet('waitingForLogin', true)
        ->assertSee('Getting a sign-in link');

    $component->call('refreshStatus')
        ->assertSee($loginUrl)
        ->assertSee('<svg', escape: false);

    Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'sh'
        && str_contains($process->command[2], "'tailscale' 'up' '--reset' '--accept-routes' '--hostname=screening-room'"));
});

test('the connected view lists peers with online devices first', function () {
    Process::fake(["'tailscale' 'status' '--json'" => Process::result(runningTailscaleStatus())]);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.integrations.tailscale')
        ->assertSeeInOrder(['seerr-box', '100.64.0.8', 'old-laptop', '100.64.0.9']);
});

test('disconnecting logs out and clears the connected flag', function () {
    Process::fake([
        "'tailscale' 'logout'" => Process::result(),
        "'tailscale' 'status' '--json'" => Process::sequence()
            ->push(Process::result(runningTailscaleStatus()))
            ->push(Process::result(tailscaleStatus())),
    ]);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.integrations.tailscale')
        ->call('disconnect')
        ->assertSee('Sign in with Tailscale');

    Process::assertRan(['tailscale', 'logout']);
    expect(app(IntegrationSettings::class)->get('tailscale.connected'))->toBeNull();
});

test('integration requests go through the tailscale proxy only when routed through tailscale', function (bool $viaTailscale) {
    $settings = app(IntegrationSettings::class);
    $settings->setMany([
        'seerr.url' => 'http://100.64.0.8:5055',
        'seerr.api_key' => 'secret',
        'seerr.via_tailscale' => $viaTailscale,
    ]);

    $proxies = [];
    Http::fake(function ($request, array $options) use (&$proxies) {
        $proxies[] = $options['proxy'] ?? null;

        return Http::response(['version' => '1.0']);
    });

    expect(app(SeerrClient::class)->testConnection())->toBeTrue()
        ->and($proxies)->toBe([$viaTailscale ? 'http://127.0.0.1:1055' : null]);
})->with(['routed' => true, 'direct' => false]);

test('the route through tailscale switch is saved with the integration', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::settings.integrations.sonarr')
        ->set('sonarrUrl', 'http://100.64.0.8:8989')
        ->set('viaTailscale', true)
        ->call('saveSonarr')
        ->assertHasNoErrors();

    expect(app(IntegrationSettings::class)->get('sonarr.via_tailscale'))->toBeTrue();

    Livewire::test('pages::settings.integrations.sonarr')->assertSet('viaTailscale', true);
});
