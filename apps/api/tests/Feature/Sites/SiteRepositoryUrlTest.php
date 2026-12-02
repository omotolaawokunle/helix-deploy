<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\Git\AuthenticatedGitCloneUrlResolver;
use App\Modules\Teams\Enums\TeamRole;

/**
 * @return array{0: User, 1: Site}
 */
function repositoryUrlFixture(): array
{
    [$organization, , $site, $deployment] = executionFixture();
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => TeamRole::ADMIN->value]);

    return [$user, $site];
}

it('accepts https and ssh repository addresses', function (string $url): void {
    [$user, $site] = repositoryUrlFixture();

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", ['repositoryUrl' => $url])
        ->assertOk()
        ->assertJsonPath('data.repositoryUrl', $url);
})->with([
    'https://github.com/org/repo.git',
    'git@github.com:org/repo.git',
    'git@gitlab.example.com:group/sub-group/repo.git',
    'ssh://git@github.com/org/repo.git',
]);

it('rejects anything else', function (string $url): void {
    [$user, $site] = repositoryUrlFixture();

    $this->actingAs($user)->patchJson("/api/v1/sites/{$site->id}", ['repositoryUrl' => $url])
        ->assertJsonValidationErrors('repositoryUrl');
})->with([
    'org/repo',
    '--upload-pack=touch /tmp/x',
    '-oProxyCommand=x@host:repo',
    'git@github.com:org/repo.git; rm -rf /',
    'git@-oProxyCommand=x:repo',
]);

it('never puts a provider token into an ssh address', function (string $url): void {
    [, $site] = repositoryUrlFixture();
    $site->forceFill(['repository_url' => $url, 'repository_provider' => 'github'])->save();
    $this->mock(CredentialVault::class)->shouldNotReceive('findGitProviderCredential', 'getGitProviderToken');

    expect(app(AuthenticatedGitCloneUrlResolver::class)->resolve($site, $site->organization))->toBe($url);
})->with(['git@github.com:org/repo.git', 'ssh://git@github.com/org/repo.git']);
