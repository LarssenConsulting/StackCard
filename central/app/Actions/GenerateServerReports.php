<?php

namespace App\Actions;

use App\Models\Server;
use App\Models\ServerReport;
use App\Models\User;
use App\Support\Reports\ReportData;
use App\Support\Reports\ReportRenderer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Builds the chosen reports of a server (client, RSSI) for a period and stores them on the private disk. */
class GenerateServerReports
{
    /**
     * @param  list<string>  $audiences
     * @return list<ServerReport>
     */
    public function __invoke(Server $server, ?User $user, array $audiences, CarbonInterface $from, CarbonInterface $to): array
    {
        $data = ReportData::for($server, $from, $to);
        $reports = [];
        foreach (array_values(array_intersect(ReportRenderer::AUDIENCES, $audiences)) as $audience) {
            $pdf = ReportRenderer::pdf($audience, $data);
            $path = "reports/{$server->id}/".Str::uuid().'.pdf';
            Storage::disk('local')->put($path, $pdf);
            $reports[] = $server->reports()->create([
                'user_id' => $user?->id, 'audience' => $audience, 'period_from' => $from->toDateString(),
                'period_to' => $to->toDateString(), 'path' => $path, 'size' => strlen($pdf),
            ]);
        }

        return $reports;
    }
}
