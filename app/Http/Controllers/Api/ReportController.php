<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ReportService;
use App\Domain\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ReportController extends ApiController
{
    /** GET /reports: los informes que puede ver el usuario. */
    public function list(Request $request): JsonResponse
    {
        return $this->json(['reports' => ReportService::available($this->user($request))]);
    }

    /** GET /reports/{key}?from=AAAA-MM-DD&to=AAAA-MM-DD (sin fechas, el mes actual). */
    public function show(Request $request, string $key): JsonResponse
    {
        $user = $this->user($request);
        SubscriptionService::assertUsable($user);
        ReportService::assertAllowed($user, $key);
        $from = $request->query('from');
        $to = $request->query('to');
        [$from, $to] = ReportService::period(is_string($from) ? $from : null, is_string($to) ? $to : null);
        return $this->json(ReportService::build((int) $user['business_id'], $key, $from, $to));
    }
}
