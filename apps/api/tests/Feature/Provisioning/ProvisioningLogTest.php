<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Provisioning\Enums\ProvisioningLogType;
use App\Modules\Provisioning\Events\DeploymentLogLine;
use App\Modules\Provisioning\Events\ProvisioningFailed;
use App\Modules\Provisioning\Jobs\ProvisionServerJob;
use App\Modules\Provisioning\Models\ProvisioningLog;
use App\Modules\Servers\Models\Server;
use App\Modules\Teams\Enums\TeamRole;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function provisioningLine(Server $server, string $runId, string $line, ProvisioningLogType $type = ProvisioningLogType::OUTPUT): void
{
    test()->travel(1)->seconds();
    ProvisioningLog::query()->create([
        'server_id' => (string) $server->getKey(), 'organization_id' => (string) $server->organization_id,
        'run_id' => $runId, 'line' => $line, 'type' => $type, 'created_at' => now(),
    ]);
}

it('returns the output of a run, or of the latest', function (): void {
    [$server, $user] = agentFixture(TeamRole::VIEWER);
    $url = "/api/v1/servers/{$server->id}/provisioning-logs";
    [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];

    $this->actingAs($user)->getJson($url)->assertOk()
        ->assertExactJson(['data' => ['runId' => null, 'status' => 'waiting', 'lines' => []]]);

    provisioningLine($server, $first, 'one');
    provisioningLine($server, $first, 'stopped', ProvisioningLogType::FAILED);
    provisioningLine($server, $second, 'two');
    provisioningLine($server, $second, 'three');

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.runId', $second)
        ->assertJsonPath('data.status', 'running')
        ->assertJsonPath('data.lines.*.line', ['two', 'three']);
    $this->getJson("{$url}?runId={$first}")->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.lines.*.line', ['one', 'stopped']);

    provisioningLine($server, $second, 'finished', ProvisioningLogType::COMPLETED);
    $this->getJson($url)->assertJsonPath('data.status', 'completed');
    $this->getJson("{$url}?runId=".Str::uuid())->assertJsonPath('data.status', 'waiting');
    $this->getJson("{$url}?runId=x")->assertUnprocessable();
});

it('does not show the output to other organizations', function (): void {
    [$server] = agentFixture();
    $other = Organization::query()->create(['name' => 'Other', 'slug' => 'o-'.Str::random(5), 'master_key_encrypted' => '{}', 'settings' => []]);
    $outsider = User::factory()->create(['email_verified_at' => now(), 'current_organization_id' => $other->id]);
    $other->users()->attach($outsider->id, ['role' => TeamRole::OWNER->value]);

    $response = $this->actingAs($outsider)->getJson("/api/v1/servers/{$server->id}/provisioning-logs");

    expect($response->status())->toBeIn([403, 404]);
});

it('records why a run stopped', function (): void {
    Event::fake([DeploymentLogLine::class, ProvisioningFailed::class]);
    [$server, $user] = agentFixture();
    $runId = (string) Str::uuid();

    (new ProvisionServerJob((string) $server->getKey(), (string) $user->getKey(), $runId, ['nginx'], []))
        ->failed(new RuntimeException('The agent is not connected.'));

    $log = ProvisioningLog::query()->sole();
    expect($log->type)->toBe(ProvisioningLogType::FAILED)
        ->and($log->line)->toBe('Provisioning stopped: The agent is not connected.');
    Event::assertDispatched(DeploymentLogLine::class, fn (DeploymentLogLine $event): bool => $event->lineId === (string) $log->getKey());
    Event::assertDispatched(ProvisioningFailed::class, fn (ProvisioningFailed $event): bool => $event->runId === $runId);
});
