<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerPhpVersion;
use App\Support\PhpVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Installed PHP branches (server_php_versions), for the CVE tracker: exact PHP version, Debian package version
 * and provenance (Ubuntu fixes without changing the PHP version), SAPIs and end of support. Fields are listed
 * one by one (ServerPhpVersion::toApi).
 */
class PhpReadController extends Controller
{
    public function server(string $server): JsonResponse
    {
        $server = Server::findByKey($server);
        $packages = $server->sections()->select('collected_at')->where('section', 'packages')
            ->whereNull('error')->whereNotNull('data')->orderByDesc('id')->first();

        return response()->json(['data' => [
            'server_id' => $server->id,
            'slug' => $server->slug,
            'os' => $server->os,
            'packages_collected_at' => $packages?->collected_at,
            'versions' => $server->phpVersions()->orderBy('id')->get()->map->toApi()->all(),
        ]]);
    }

    /** Every installed branch of the fleet (revoked servers aside), optionally of one `branch` or one `status`. */
    public function fleet(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $branch = $request->query('branch');
        if ($status !== null && (! is_string($status) || ! array_key_exists($status, PhpVersions::STATUSES))) {
            return $this->invalid('status must be one of: '.implode(', ', array_keys(PhpVersions::STATUSES)));
        }
        if ($branch !== null && (! is_string($branch) || ! preg_match('/\A\d+\.\d+\z/', $branch))) {
            return $this->invalid('branch must look like 8.3');
        }

        // Revoked servers are left out, as in /updates.
        $query = ServerPhpVersion::query()->with('server')
            ->whereHas('server', fn ($q) => $q->where('status', '!=', Server::STATUS_REVOKED))
            ->orderBy('server_id')->orderBy('id');
        if ($branch !== null) {
            $query->where('branch', $branch);
        }
        match ($status) {
            'eol' => $query->where('supported_until', '<', PhpVersions::eolBefore()),
            'ending' => $query->where('supported_until', '>=', PhpVersions::eolBefore())
                ->where('supported_until', '<', PhpVersions::endingBefore()),
            'supported' => $query->where('supported_until', '>=', PhpVersions::endingBefore()),
            'unknown' => $query->whereNull('supported_until'),
            default => null,
        };

        return response()->json(['data' => $query->get()->map(fn (ServerPhpVersion $row) => [
            'server_id' => $row->server_id,
            'slug' => $row->server->slug,
            'name' => $row->server->name,
            ...$row->toApi(),
        ])->all()]);
    }

    private function invalid(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
