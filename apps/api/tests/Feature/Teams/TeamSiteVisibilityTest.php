<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

/**
 * @return list<string>
 */
function listedDomains(TestResponse $response): array
{
    return collect($response->assertOk()->json('data'))->pluck('domain')->sort()->values()->all();
}

it('lists only sites in the projects a scoped member can see', function (): void {
    $f = siteVisibilityFixture();

    expect(listedDomains($this->actingAs($f['scoped'])->getJson("/api/v1/organizations/{$f['org']->id}/sites")))
        ->toBe(['allowed-app.example.test']);

    expect(listedDomains($this->actingAs($f['scoped'])->getJson("/api/v1/servers/{$f['server']->id}/sites")))
        ->toBe(['allowed-app.example.test']);
});

it('lists every site for the owner and for members without project scope', function (string $who): void {
    $f = siteVisibilityFixture();
    $all = ['allowed-app.example.test', 'blocked-app.example.test', 'loose-app.example.test'];

    expect(listedDomains($this->actingAs($f[$who])->getJson("/api/v1/organizations/{$f['org']->id}/sites")))
        ->toBe($all);

    expect(listedDomains($this->actingAs($f[$who])->getJson("/api/v1/servers/{$f['server']->id}/sites")))
        ->toBe($all);
})->with(['owner', 'unscoped']);

it('hides sites outside the visible projects from jump-to search', function (): void {
    $f = siteVisibilityFixture();
    $url = "/api/v1/organizations/{$f['org']->id}/sites?search=app&perPage=5";

    expect(listedDomains($this->actingAs($f['scoped'])->getJson($url)))
        ->toBe(['allowed-app.example.test']);

    expect(listedDomains($this->actingAs($f['scoped'])->getJson("/api/v1/organizations/{$f['org']->id}/sites?search=blocked")))
        ->toBe([]);

    expect(listedDomains($this->actingAs($f['owner'])->getJson($url)))
        ->toHaveCount(3);

    expect(listedDomains($this->actingAs($f['unscoped'])->getJson($url)))
        ->toHaveCount(3);
});

it('forbids a scoped member from opening sites outside their projects', function (): void {
    $f = siteVisibilityFixture();

    $this->actingAs($f['scoped'])
        ->getJson("/api/v1/sites/{$f['allowed']->id}")
        ->assertOk()
        ->assertJsonPath('data.domain', 'allowed-app.example.test');

    $this->actingAs($f['scoped'])
        ->getJson("/api/v1/sites/{$f['blocked']->id}")
        ->assertForbidden();

    $this->actingAs($f['scoped'])
        ->getJson("/api/v1/sites/{$f['unassigned']->id}")
        ->assertForbidden();
});

it('lets the owner and members without project scope open every site', function (string $who): void {
    $f = siteVisibilityFixture();

    foreach (['allowed', 'blocked', 'unassigned'] as $site) {
        $this->actingAs($f[$who])
            ->getJson("/api/v1/sites/{$f[$site]->id}")
            ->assertOk()
            ->assertJsonPath('data.domain', $f[$site]->domain);
    }
})->with(['owner', 'unscoped']);

it('applies project scope in the site update policy', function (): void {
    $f = siteVisibilityFixture();

    expect($f['owner']->can('update', $f['blocked']))->toBeTrue()
        ->and($f['scoped']->can('update', $f['allowed']))->toBeFalse()
        ->and($f['scoped']->can('view', $f['blocked']))->toBeFalse()
        ->and($f['scoped']->can('view', $f['unassigned']))->toBeFalse()
        ->and($f['scoped']->can('view', $f['allowed']))->toBeTrue();
});
