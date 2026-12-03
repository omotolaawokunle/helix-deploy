<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateAgentGateway;
use App\Modules\Audit\Controllers\AuditLogController;
use App\Modules\Auth\Controllers\ApiTokenController;
use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Controllers\EmailVerificationLinkController;
use App\Modules\Commands\Controllers\CommandController;
use App\Modules\Commands\Controllers\SiteCommandController;
use App\Modules\Commands\Controllers\CommandStreamController;
use App\Modules\Databases\Controllers\BackupDestinationController;
use App\Modules\Databases\Controllers\DatabaseBackupController;
use App\Modules\Databases\Controllers\ServerDatabaseManagementController;
use App\Modules\Integrations\Controllers\CloudflareController;
use App\Modules\Integrations\Controllers\DigitalOceanController;
use App\Modules\Integrations\Controllers\ProjectDnsZoneController;
use App\Modules\Notifications\Controllers\NotificationChannelController;
use App\Modules\Organizations\Controllers\InvitationAcceptRedirectController;
use App\Modules\Organizations\Controllers\OrganizationController;
use App\Modules\Organizations\Controllers\OrganizationInvitationController;
use App\Modules\Organizations\Controllers\OrganizationMemberController;
use App\Modules\Projects\Controllers\EnvironmentController;
use App\Modules\Projects\Controllers\ProjectController;
use App\Modules\Provisioning\Controllers\ProvisioningController;
use App\Modules\Provisioning\Controllers\ProvisioningVersionController;
use App\Modules\Provisioning\Controllers\ProvisioningTemplateController;
use App\Modules\Servers\Controllers\ServerSslController;
use App\Modules\Servers\Controllers\AgentController;
use App\Modules\Servers\Controllers\ServerAgentController;
use App\Modules\Servers\Controllers\ServerController;
use App\Modules\Servers\Controllers\ServerGroupController;
use App\Modules\Servers\Controllers\ServerLogController;
use App\Modules\Servers\Controllers\ServerDatabaseController;
use App\Modules\Servers\Controllers\ServerServiceCredentialController;
use App\Modules\Servers\Controllers\ServerServiceController;
use App\Modules\Teams\Controllers\TeamController;
use App\Modules\Teams\Controllers\TeamMemberController;
use App\Modules\Pipelines\Controllers\PipelineController;
use App\Modules\Pipelines\Controllers\PipelineRunController;
use App\Modules\Deployments\Controllers\DeploymentController;
use App\Modules\Monitoring\Controllers\MonitoringController;
use App\Modules\Deployments\Controllers\DeploymentStreamController;
use App\Modules\CronJobs\Controllers\CronJobController;
use App\Modules\Daemons\Controllers\DaemonController;
use App\Modules\Sites\Controllers\GitProviderController;
use App\Modules\Servers\Controllers\CloudProviderController;
use App\Modules\Sites\Controllers\EnvVarController;
use App\Modules\Sites\Controllers\NginxConfigController;
use App\Modules\Sites\Controllers\SiteController;
use App\Modules\Sites\Controllers\SiteLaravelWorkersController;
use App\Modules\Sites\Controllers\SiteDatabaseController;
use App\Modules\Sites\Controllers\SiteDnsController;
use App\Modules\Sites\Controllers\SiteDomainController;
use App\Modules\Sites\Controllers\SiteLogController;
use App\Modules\Sites\Controllers\SiteMaintenanceController;
use App\Modules\Sites\Controllers\SiteSslController;
use App\Modules\BuildRunners\Controllers\BuildRunnerController;
use App\Modules\Deployments\Controllers\DeployWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/hooks/sites/{webhookToken}', [DeployWebhookController::class, 'store'])
    ->middleware('throttle:120,1')
    ->name('hooks.sites.deploy');

// Requests from agents and their gateway. The public proxy refuses everything under internal/.
Route::post('/v1/agent/enroll', [AgentController::class, 'enroll'])
    ->middleware('throttle:30,1');
Route::post('/internal/agents/{agentId}/authorize', [AgentController::class, 'authorizeConnection'])
    ->middleware(AuthenticateAgentGateway::class)
    ->whereUuid('agentId');

Route::prefix('v1/auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:6,1');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:6,1');

    Route::middleware(['auth:sanctum', 'auth.session'])->group(function (): void {
        Route::get('/user', [AuthController::class, 'user']);
        Route::patch('/user', [AuthController::class, 'updateProfile']);
        Route::post('/password', [AuthController::class, 'changePassword']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail']);
        Route::post('/email/resend', [AuthController::class, 'resendVerificationEmail']);
        Route::get('/tokens', [ApiTokenController::class, 'index']);
        Route::post('/tokens', [ApiTokenController::class, 'store']);
        Route::delete('/tokens/{token}', [ApiTokenController::class, 'destroy']);
    });
});

// Legacy signed links issued when this route lived under the /api prefix.
Route::get('/email/verify/{id}/{hash}', EmailVerificationLinkController::class)
    ->middleware(['signed', 'throttle:6,1']);

Route::get('/v1/organizations/invitations/accept', InvitationAcceptRedirectController::class)
    ->middleware(['signed', 'throttle:6,1'])
    ->name('organizations.invitations.accept');

Route::middleware(['auth:sanctum', 'auth.session', 'verified', 'api.token.abilities'])->prefix('v1')->group(function (): void {
    Route::post('/organizations/invitations/accept', [OrganizationInvitationController::class, 'accept']);
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::post('/organizations', [OrganizationController::class, 'store']);
    Route::get('/organizations/{org}', [OrganizationController::class, 'show']);
    Route::patch('/organizations/{org}', [OrganizationController::class, 'update']);
    Route::delete('/organizations/{org}', [OrganizationController::class, 'destroy']);
    Route::get('/organizations/{org}/members', [OrganizationMemberController::class, 'index']);
    Route::post('/organizations/{org}/invitations', [OrganizationMemberController::class, 'invite']);
    Route::patch('/organizations/{org}/members/{user}', [OrganizationMemberController::class, 'update']);
    Route::delete('/organizations/{org}/members/{user}', [OrganizationMemberController::class, 'destroy']);
    Route::post('/organizations/{org}/switch', [OrganizationController::class, 'switchOrganization']);
    Route::get('/organizations/{org}/audit-logs', [AuditLogController::class, 'indexForOrganization']);
    Route::get('/organizations/{org}/audit-logs/export', [AuditLogController::class, 'export']);
    Route::get('/cron-jobs/describe', [CronJobController::class, 'describe']);
    Route::get('/organizations/{org}/deployments', [DeploymentController::class, 'indexForOrganization']);
    Route::get('/organizations/{org}/monitoring/servers', [MonitoringController::class, 'servers']);
    Route::get('/organizations/{org}/teams', [TeamController::class, 'index']);
    Route::post('/organizations/{org}/teams', [TeamController::class, 'store']);
    Route::get('/teams/{team}', [TeamController::class, 'show']);
    Route::patch('/teams/{team}', [TeamController::class, 'update']);
    Route::delete('/teams/{team}', [TeamController::class, 'destroy']);
    Route::put('/teams/{team}/projects', [TeamController::class, 'syncProjects']);
    Route::get('/teams/{team}/members', [TeamMemberController::class, 'index']);
    Route::post('/teams/{team}/members', [TeamMemberController::class, 'store']);
    Route::patch('/teams/{team}/members/{user}', [TeamMemberController::class, 'update']);
    Route::delete('/teams/{team}/members/{user}', [TeamMemberController::class, 'destroy']);
    Route::get('/organizations/{org}/notification-channels', [NotificationChannelController::class, 'index']);
    Route::post('/organizations/{org}/notification-channels', [NotificationChannelController::class, 'store']);
    Route::put('/notification-channels/{channel}', [NotificationChannelController::class, 'update']);
    Route::delete('/notification-channels/{channel}', [NotificationChannelController::class, 'destroy']);
    Route::post('/notification-channels/{channel}/test', [NotificationChannelController::class, 'test'])
        ->middleware('throttle:6,1');
    Route::get('/organizations/{org}/pipelines', [PipelineController::class, 'index']);
    Route::post('/organizations/{org}/pipelines', [PipelineController::class, 'store']);
    Route::get('/pipelines/{pipeline}', [PipelineController::class, 'show']);
    Route::patch('/pipelines/{pipeline}', [PipelineController::class, 'update']);
    Route::delete('/pipelines/{pipeline}', [PipelineController::class, 'destroy']);
    Route::post('/pipeline-runs/{pipelineRun}/approve', [PipelineRunController::class, 'approve']);
    Route::post('/pipeline-runs/{pipelineRun}/reject', [PipelineRunController::class, 'reject']);
    Route::get('/organizations/{org}/projects', [ProjectController::class, 'index']);
    Route::post('/organizations/{org}/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{project}', [ProjectController::class, 'show']);
    Route::patch('/projects/{project}', [ProjectController::class, 'update']);
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy']);
    Route::get('/projects/{project}/environments', [EnvironmentController::class, 'index']);
    Route::post('/projects/{project}/environments', [EnvironmentController::class, 'store']);
    Route::get('/environments/{environment}', [EnvironmentController::class, 'show']);
    Route::patch('/projects/{project}/environments/{environment}', [EnvironmentController::class, 'update']);
    Route::delete('/projects/{project}/environments/{environment}', [EnvironmentController::class, 'destroy']);
    Route::get('/organizations/{org}/server-groups', [ServerGroupController::class, 'index']);
    Route::post('/organizations/{org}/server-groups', [ServerGroupController::class, 'store']);
    Route::get('/server-groups/{serverGroup}', [ServerGroupController::class, 'show']);
    Route::patch('/server-groups/{serverGroup}', [ServerGroupController::class, 'update']);
    Route::delete('/server-groups/{serverGroup}', [ServerGroupController::class, 'destroy']);
    Route::put('/server-groups/{serverGroup}/servers', [ServerGroupController::class, 'syncServers']);
    Route::get('/organizations/{org}/servers', [ServerController::class, 'index']);
    Route::post('/organizations/{org}/servers', [ServerController::class, 'store']);
    Route::get('/servers/{server}', [ServerController::class, 'show']);
    Route::patch('/servers/{server}', [ServerController::class, 'update']);
    Route::delete('/servers/{server}', [ServerController::class, 'destroy']);
    Route::post('/servers/{server}/test-connection', [ServerController::class, 'testConnection']);
    Route::post('/servers/{server}/agent', [ServerAgentController::class, 'store']);
    Route::delete('/servers/{server}/agent', [ServerAgentController::class, 'destroy']);
    Route::delete('/servers/{server}/ssh-key', [ServerAgentController::class, 'destroySshKey']);
    Route::get('/organizations/{org}/build-runners', [BuildRunnerController::class, 'index']);
    Route::post('/organizations/{org}/build-runners', [BuildRunnerController::class, 'store']);
    Route::get('/build-runners/{buildRunner}', [BuildRunnerController::class, 'show']);
    Route::patch('/build-runners/{buildRunner}', [BuildRunnerController::class, 'update']);
    Route::delete('/build-runners/{buildRunner}', [BuildRunnerController::class, 'destroy']);
    Route::post('/build-runners/{buildRunner}/test-connection', [BuildRunnerController::class, 'testConnection']);
    Route::get('/servers/{server}/commands', [CommandController::class, 'index']);
    Route::post('/servers/{server}/commands', [CommandController::class, 'store']);
    Route::get('/sites/{site}/commands', [SiteCommandController::class, 'index']);
    Route::post('/sites/{site}/commands', [SiteCommandController::class, 'store']);
    Route::get('/commands/{command}/stream', [CommandStreamController::class, 'stream']);
    Route::post('/commands/{command}/cancel', [CommandController::class, 'cancel']);
    Route::get('/servers/{server}/audit-logs', [AuditLogController::class, 'indexForServer']);
    Route::post('/servers/{server}/provision', [ProvisioningController::class, 'provision']);
    Route::get('/servers/{server}/provisioning-logs', [ProvisioningController::class, 'logs']);
    Route::get('/provisioning/service-versions', [ProvisioningVersionController::class, 'index']);
    Route::get('/organizations/{org}/provisioning-templates', [ProvisioningTemplateController::class, 'index']);
    Route::post('/organizations/{org}/provisioning-templates', [ProvisioningTemplateController::class, 'store']);
    Route::get('/provisioning-templates/{provisioningTemplate}', [ProvisioningTemplateController::class, 'show']);
    Route::patch('/provisioning-templates/{provisioningTemplate}', [ProvisioningTemplateController::class, 'update']);
    Route::delete('/provisioning-templates/{provisioningTemplate}', [ProvisioningTemplateController::class, 'destroy']);
    Route::get('/organizations/{org}/git-providers', [GitProviderController::class, 'index']);
    Route::post('/organizations/{org}/git-providers', [GitProviderController::class, 'store']);
    Route::delete('/organizations/{org}/git-providers/{provider}', [GitProviderController::class, 'destroy']);
    Route::get('/organizations/{org}/git-providers/{provider}/repositories', [GitProviderController::class, 'repositories']);
    Route::get('/organizations/{org}/git-providers/{provider}/repositories/{owner}/{repo}/branches', [GitProviderController::class, 'branches']);
    Route::get('/organizations/{org}/cloud-providers', [CloudProviderController::class, 'index']);
    Route::post('/organizations/{org}/cloud-providers', [CloudProviderController::class, 'store']);
    Route::delete('/organizations/{org}/cloud-providers/{provider}', [CloudProviderController::class, 'destroy']);
    Route::get('/organizations/{org}/cloud-providers/{provider}/instances', [CloudProviderController::class, 'instances']);
    Route::get('/organizations/{org}/integrations/cloudflare', [CloudflareController::class, 'show']);
    Route::post('/organizations/{org}/integrations/cloudflare/connect', [CloudflareController::class, 'connect']);
    Route::delete('/organizations/{org}/integrations/cloudflare/disconnect', [CloudflareController::class, 'disconnect']);
    Route::get('/organizations/{org}/integrations/cloudflare/zones', [CloudflareController::class, 'zones']);
    Route::get('/organizations/{org}/integrations/digitalocean', [DigitalOceanController::class, 'show']);
    Route::post('/organizations/{org}/integrations/digitalocean/connect', [DigitalOceanController::class, 'connect']);
    Route::delete('/organizations/{org}/integrations/digitalocean/disconnect', [DigitalOceanController::class, 'disconnect']);
    Route::get('/organizations/{org}/integrations/digitalocean/zones', [DigitalOceanController::class, 'zones']);
    Route::get('/projects/{project}/dns-zones', [ProjectDnsZoneController::class, 'index']);
    Route::post('/projects/{project}/dns-zones', [ProjectDnsZoneController::class, 'store']);
    Route::delete('/projects/{project}/dns-zones/{projectDnsZone}', [ProjectDnsZoneController::class, 'destroy']);
    Route::get('/organizations/{org}/sites', [SiteController::class, 'index']);
    Route::get('/servers/{server}/sites', [SiteController::class, 'indexForServer']);
    Route::post('/servers/{server}/sites', [SiteController::class, 'store']);
    Route::get('/sites/{site}', [SiteController::class, 'show']);
    Route::patch('/sites/{site}', [SiteController::class, 'update']);
    Route::put('/sites/{site}/maintenance', [SiteMaintenanceController::class, 'update']);
    Route::put('/sites/{site}/domains', [SiteDomainController::class, 'update']);
    Route::post('/sites/{site}/webhook-secret/rotate', [SiteController::class, 'rotateWebhookSecret']);
    Route::post('/sites/{site}/claim', [SiteController::class, 'claim']);
    Route::delete('/sites/{site}', [SiteController::class, 'destroy']);
    Route::post('/sites/{site}/laravel-workers', [SiteLaravelWorkersController::class, 'store']);
    Route::post('/sites/{site}/dns/retry', [SiteDnsController::class, 'retry']);
    Route::post('/sites/{site}/ssl/retry', [SiteSslController::class, 'retry']);
    Route::post('/sites/{site}/ssl/renew', [SiteSslController::class, 'renew']);
    Route::get('/sites/{site}/nginx-config', [NginxConfigController::class, 'show']);
    Route::put('/sites/{site}/nginx-config', [NginxConfigController::class, 'update']);
    Route::get('/sites/{site}/env-vars', [EnvVarController::class, 'index']);
    Route::get('/sites/{site}/linkable-credentials', [EnvVarController::class, 'linkableCredentials']);
    Route::post('/sites/{site}/env-vars', [EnvVarController::class, 'store']);
    Route::patch('/sites/{site}/env-vars/{credential}', [EnvVarController::class, 'update']);
    Route::delete('/sites/{site}/env-vars/{credential}', [EnvVarController::class, 'destroy']);
    Route::get('/sites/{site}/env-vars/{credential}/reveal', [EnvVarController::class, 'reveal']);
    Route::post('/sites/{site}/env-vars/sync', [EnvVarController::class, 'sync']);
    Route::get('/sites/{site}/env-vars/pull', [EnvVarController::class, 'pullPreview']);
    Route::post('/sites/{site}/env-vars/pull', [EnvVarController::class, 'pull']);
    Route::get('/sites/{site}/logs', [SiteLogController::class, 'show']);
    Route::get('/sites/{site}/database/tables', [SiteDatabaseController::class, 'tables']);
    // A table name can have a slash in it.
    Route::get('/sites/{site}/database/tables/{table}/rows', [SiteDatabaseController::class, 'rows'])->where('table', '.+');
    Route::get('/sites/{site}/database/tables/{table}/rows/count', [SiteDatabaseController::class, 'count'])->where('table', '.+');
    Route::get('/sites/{site}/database/tables/{table}/rows/value', [SiteDatabaseController::class, 'value'])->where('table', '.+');
    Route::get('/servers/{server}/cron-jobs', [CronJobController::class, 'index']);
    Route::post('/servers/{server}/cron-jobs', [CronJobController::class, 'store']);
    Route::patch('/servers/{server}/cron-jobs/{cronJob}', [CronJobController::class, 'update']);
    Route::delete('/servers/{server}/cron-jobs/{cronJob}', [CronJobController::class, 'destroy']);
    Route::post('/servers/{server}/cron-jobs/{cronJob}/toggle', [CronJobController::class, 'toggle']);
    Route::post('/servers/{server}/cron-jobs/sync', [CronJobController::class, 'sync']);
    Route::get('/servers/{server}/daemons', [DaemonController::class, 'index']);
    Route::post('/servers/{server}/daemons', [DaemonController::class, 'store']);
    Route::post('/servers/{server}/daemons/{daemon}/restart', [DaemonController::class, 'restart']);
    Route::post('/servers/{server}/daemons/{daemon}/start', [DaemonController::class, 'start']);
    Route::post('/servers/{server}/daemons/{daemon}/stop', [DaemonController::class, 'stop']);
    Route::delete('/servers/{server}/daemons/{daemon}', [DaemonController::class, 'destroy']);
    Route::get('/servers/{server}/daemons/{daemon}/logs', [DaemonController::class, 'logs']);
    Route::get('/servers/{server}/logs', [ServerLogController::class, 'show']);
    Route::get('/servers/{server}/services', [ServerServiceController::class, 'index']);
    Route::post('/servers/{server}/services/sync-status', [ServerServiceController::class, 'syncStatus']);
    Route::post('/servers/{server}/services/{service}/start', [ServerServiceController::class, 'start']);
    Route::post('/servers/{server}/services/{service}/stop', [ServerServiceController::class, 'stop']);
    Route::post('/servers/{server}/services/{service}/restart', [ServerServiceController::class, 'restart']);
    Route::get('/servers/{server}/service-credentials', [ServerServiceCredentialController::class, 'index']);
    Route::post('/servers/{server}/service-credentials/{credential}/reveal', [ServerServiceCredentialController::class, 'reveal']);
    Route::get('/servers/{server}/databases', [ServerDatabaseController::class, 'databases']);
    Route::get('/servers/{server}/databases/{database}/tables', [ServerDatabaseController::class, 'tables']);
    // A table name can have a slash in it.
    Route::get('/servers/{server}/databases/{database}/tables/{table}/rows', [ServerDatabaseController::class, 'rows'])->where('table', '.+');
    Route::get('/servers/{server}/databases/{database}/tables/{table}/rows/count', [ServerDatabaseController::class, 'count'])->where('table', '.+');
    Route::get('/servers/{server}/databases/{database}/tables/{table}/rows/value', [ServerDatabaseController::class, 'value'])->where('table', '.+');
    Route::post('/servers/{server}/databases', [ServerDatabaseManagementController::class, 'store']);
    Route::delete('/servers/{server}/databases/{database}', [ServerDatabaseManagementController::class, 'destroy']);
    Route::get('/servers/{server}/database-operations', [ServerDatabaseManagementController::class, 'operations']);
    Route::get('/servers/{server}/database-users', [ServerDatabaseManagementController::class, 'users']);
    Route::post('/servers/{server}/database-users', [ServerDatabaseManagementController::class, 'storeUser']);
    Route::delete('/database-users/{databaseUser}', [ServerDatabaseManagementController::class, 'destroyUser']);
    Route::post('/database-users/{databaseUser}/reveal', [ServerDatabaseManagementController::class, 'revealPassword']);
    Route::get('/servers/{server}/database-backups', [DatabaseBackupController::class, 'index']);
    Route::post('/servers/{server}/database-backups', [DatabaseBackupController::class, 'store']);
    Route::post('/servers/{server}/database-restores', [DatabaseBackupController::class, 'restore']);
    Route::delete('/database-backups/{backup}', [DatabaseBackupController::class, 'destroy']);
    Route::get('/servers/{server}/backup-schedules', [DatabaseBackupController::class, 'schedules']);
    Route::post('/servers/{server}/backup-schedules', [DatabaseBackupController::class, 'storeSchedule']);
    Route::put('/backup-schedules/{schedule}', [DatabaseBackupController::class, 'updateSchedule']);
    Route::delete('/backup-schedules/{schedule}', [DatabaseBackupController::class, 'destroySchedule']);
    Route::get('/organizations/{org}/database-backups', [DatabaseBackupController::class, 'indexForOrganization']);
    Route::get('/organizations/{org}/backup-destinations', [BackupDestinationController::class, 'index']);
    Route::post('/organizations/{org}/backup-destinations', [BackupDestinationController::class, 'store']);
    Route::put('/backup-destinations/{destination}', [BackupDestinationController::class, 'update']);
    Route::delete('/backup-destinations/{destination}', [BackupDestinationController::class, 'destroy']);
    Route::get('/servers/{server}/ssl-certificates', [ServerSslController::class, 'index']);
    Route::post('/servers/{server}/ssl-certificates/sync', [ServerSslController::class, 'sync']);
    Route::post('/servers/{server}/ssl-certificates/adopt', [ServerSslController::class, 'adopt']);
    Route::post('/servers/{server}/ssl-certificates/renew', [ServerSslController::class, 'renew']);
    Route::get('/sites/{site}/deployments', [DeploymentController::class, 'indexForSite']);
    Route::post('/sites/{site}/deployments', [DeploymentController::class, 'store']);
    Route::get('/deployments/{deployment}', [DeploymentController::class, 'show']);
    Route::post('/deployments/{deployment}/cancel', [DeploymentController::class, 'cancel']);
    Route::post('/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback']);
    Route::get('/deployments/{deployment}/stream', [DeploymentStreamController::class, 'stream']);
});

