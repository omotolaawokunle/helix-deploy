<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Provisioning\DTOs\ProvisionServerDTO;
use App\Modules\Provisioning\Enums\ProvisioningLogType;
use App\Modules\Provisioning\Jobs\ProvisionServerJob;
use App\Modules\Provisioning\Models\ProvisioningLog;
use App\Modules\Provisioning\Rules\ProvisionOptionsValidator;
use App\Modules\Servers\Models\Server;
use App\Packages\Provisioning\Enums\MysqlVersion;
use App\Packages\Provisioning\Enums\NodejsVersion;
use App\Packages\Provisioning\Enums\PhpVersion;
use App\Packages\Provisioning\Enums\PostgresqlVersion;
use App\Packages\Provisioning\Enums\PythonVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProvisioningController extends Controller
{
    public function __construct(
        private readonly ProvisionOptionsValidator $provisionOptionsValidator,
    ) {
    }

    public function provision(Server $server, Request $request): JsonResponse
    {
        $this->authorize('provision', $server);

        $validated = $request->validate([
            'scripts' => ['required', 'array', 'min:1'],
            'scripts.*' => [
                'required',
                'string',
                Rule::in([
                    'create-deploy-user',
                    'nginx',
                    'php',
                    'mysql',
                    'postgresql',
                    'redis',
                    'nodejs',
                    'python',
                    'go',
                    'supervisor',
                    'docker',
                    'certbot',
                ]),
            ],
            'options' => ['nullable', 'array'],
            'options.phpVersion' => ['nullable', 'string', Rule::in(PhpVersion::values())],
            'options.nodeVersion' => ['nullable', 'integer', Rule::in(NodejsVersion::values())],
            'options.postgresqlVersion' => ['nullable', 'string', Rule::in(PostgresqlVersion::values())],
            'options.mysqlVersion' => ['nullable', 'string', Rule::in(MysqlVersion::values())],
            'options.pythonVersion' => ['nullable', 'string', Rule::in(PythonVersion::values())],
            'options.redisPassword' => ['nullable', 'string', 'min:8'],
        ]);

        $validator = Validator::make($validated, []);
        $this->provisionOptionsValidator->validate(
            $validated['scripts'],
            $validated['options'] ?? [],
            $validator,
        );
        $validator->validate();

        $request->replace($validated);
        $dto = ProvisionServerDTO::fromRequest($request);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        $runId = (string) Str::uuid();

        ProvisionServerJob::dispatch(
            serverId: (string) $server->getKey(),
            actorId: (string) $actor->getKey(),
            runId: $runId,
            scripts: $dto->scripts,
            options: $dto->options,
        );

        return response()->json([
            'jobId' => $runId,
            'channel' => "server.{$server->getKey()}.provisioning",
        ], 202);
    }

    /**
     * The output of one run, or of the latest if none is given.
     */
    public function logs(Server $server, Request $request): JsonResponse
    {
        $this->authorize('view', $server);

        $validated = $request->validate(['runId' => ['nullable', 'uuid']]);

        $logs = ProvisioningLog::query()->where('server_id', (string) $server->getKey());
        $runId = $validated['runId'] ?? (clone $logs)->latest('created_at')->orderByDesc('id')->value('run_id');

        // IDs are in the order in which they were created.
        $lines = $runId === null
            ? collect()
            : $logs->where('run_id', $runId)->orderBy('id')->get(['id', 'line', 'type']);
        $last = $lines->last()?->type;

        return response()->json(['data' => [
            'runId' => $runId,
            'status' => match ($last) {
                null => 'waiting',
                ProvisioningLogType::OUTPUT => 'running',
                default => $last->value,
            },
            'lines' => $lines->map(fn (ProvisioningLog $log): array => [
                'id' => (string) $log->getKey(),
                'line' => $log->line,
            ])->values(),
        ]]);
    }
}
