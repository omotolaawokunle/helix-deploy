<?php

declare(strict_types=1);

use App\Modules\Deployments\Enums\DeploymentStatus;
use App\Modules\Deployments\Enums\DeploymentType;
use App\Modules\Deployments\Enums\TriggerType;
use App\Modules\Deployments\Events\DeploymentStarted;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Integrations\Enums\DnsStatus;
use App\Modules\Integrations\Jobs\ProvisionSiteDnsJob;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Jobs\IssueSiteSslJob;
use App\Modules\Sites\Models\Site;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Make a fixture site deployable and give it failed DNS and SSL, so a deploy and
 * both retries succeed for anyone the policy lets through.
 */
function makeSiteActionable(Site $site): Site
{
    $site->forceFill([
        'repository_url' => 'git@github.com:helix/example.git',
        'repository_provider' => 'github',
        'auto_create_dns' => true,
        'dns_status' => DnsStatus::FAILED->value,
        'enable_ssl' => true,
        'ssl_status' => SslStatus::FAILED->value,
    ])->save();

    return $site;
}

function scopedSiteDeployment(Site $site): Deployment
{
    return Deployment::query()->withoutGlobalScope('owned_by_organization')->create([
        'site_id' => (string) $site->getKey(),
        'organization_id' => (string) $site->organization_id,
        'type' => DeploymentType::DEPLOY,
        'status' => DeploymentStatus::SUCCESS,
        'trigger_type' => TriggerType::MANUAL,
        'branch' => 'main',
    ]);
}

beforeEach(function (): void {
    Queue::fake();
    Event::fake([DeploymentStarted::class]);
});

it('forbids a scoped developer from deploying or retrying DNS and SSL on a site in another project', function (): void {
    $f = siteVisibilityFixture();

    foreach (['blocked', 'unassigned'] as $key) {
        $site = makeSiteActionable($f[$key]);

        $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/deployments")->assertForbidden();
        $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/dns/retry")->assertForbidden();
        $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/ssl/retry")->assertForbidden();
    }

    expect(Deployment::query()->withoutGlobalScope('owned_by_organization')->count())->toBe(0);
    Queue::assertNotPushed(ProvisionSiteDnsJob::class);
    Queue::assertNotPushed(IssueSiteSslJob::class);
});

it('lets a scoped developer deploy and retry DNS and SSL on a site in their project', function (): void {
    $f = siteVisibilityFixture();
    $site = makeSiteActionable($f['allowed']);

    $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/deployments")->assertAccepted();
    $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/dns/retry")->assertAccepted();
    $this->actingAs($f['scoped'])->postJson("/api/v1/sites/{$site->id}/ssl/retry")->assertAccepted();
});

it('lets an unscoped developer deploy and retry DNS and SSL on any project\'s site', function (): void {
    $f = siteVisibilityFixture();
    $site = makeSiteActionable($f['blocked']);

    $this->actingAs($f['unscoped'])->postJson("/api/v1/sites/{$site->id}/deployments")->assertAccepted();
    $this->actingAs($f['unscoped'])->postJson("/api/v1/sites/{$site->id}/dns/retry")->assertAccepted();
    $this->actingAs($f['unscoped'])->postJson("/api/v1/sites/{$site->id}/ssl/retry")->assertAccepted();

    Queue::assertPushed(ProvisionSiteDnsJob::class);
    Queue::assertPushed(IssueSiteSslJob::class);
});

it('hides deployments of sites outside a scoped developer\'s projects', function (): void {
    $f = siteVisibilityFixture();
    $blocked = scopedSiteDeployment($f['blocked']);
    $allowed = scopedSiteDeployment($f['allowed']);

    $this->actingAs($f['scoped'])->getJson("/api/v1/deployments/{$blocked->id}")->assertForbidden();
    $this->actingAs($f['scoped'])->postJson("/api/v1/deployments/{$blocked->id}/rollback")->assertForbidden();
    $this->actingAs($f['scoped'])->getJson("/api/v1/deployments/{$allowed->id}")->assertOk();

    expect($f['scoped']->can('view', $blocked))->toBeFalse()
        ->and($f['scoped']->can('viewLogs', $blocked))->toBeFalse()
        ->and($f['scoped']->can('rollback', $blocked))->toBeFalse()
        ->and($f['scoped']->can('rollback', $allowed))->toBeTrue()
        ->and($f['unscoped']->can('view', $blocked))->toBeTrue()
        ->and($f['unscoped']->can('rollback', $blocked))->toBeTrue()
        ->and($f['owner']->can('cancel', $blocked))->toBeTrue();
});

it('lists only deployments of a scoped developer\'s projects on the organization deployments page', function (): void {
    $f = siteVisibilityFixture();

    foreach (['allowed', 'blocked', 'unassigned'] as $key) {
        scopedSiteDeployment($f[$key]);
    }

    $url = "/api/v1/organizations/{$f['org']->id}/deployments";
    $listedSites = fn ($user): array => collect($this->actingAs($user)->getJson($url)->assertOk()->json('data'))
        ->pluck('siteId')->sort()->values()->all();

    expect($listedSites($f['scoped']))->toBe([(string) $f['allowed']->id]);

    $all = collect(['allowed', 'blocked', 'unassigned'])->map(fn ($k) => (string) $f[$k]->id)->sort()->values()->all();
    expect($listedSites($f['unscoped']))->toBe($all)
        ->and($listedSites($f['owner']))->toBe($all);
});
