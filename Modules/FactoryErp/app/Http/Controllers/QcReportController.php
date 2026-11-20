<?php

namespace Modules\FactoryErp\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Http\Controllers\Concerns\FindsFactory;
use Modules\FactoryErp\Services\Floor;
use Modules\FactoryErp\Services\Lines;
use Modules\FactoryErp\Services\QualityReports;

/**
 * Quality reports (read with factory_erp.view, rate-limited like exports):
 * defect Pareto, supplier pass rate and DHU trend for a period of at most
 * a year (the last 30 days when left out).
 */
class QcReportController extends Controller
{
    use FindsFactory;

    public function __construct(private Floor $floor, private QualityReports $reports, private Lines $lines) {}

    public function show(Request $request, string $organization, string $report): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('factory_erp.view', $unit);
        if (! in_array($report, ['pareto', 'suppliers', 'dhu'], true)) {
            throw FactoryException::notFound('report');
        }
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'place' => ['nullable', 'in:floor,incoming'],
            'order_id' => ['nullable', 'string', 'size:26'],
            'line_id' => ['nullable', 'string', 'size:26'],
            'supplier_party_id' => ['nullable', 'string', 'size:26'],
        ]);
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], 'UTC') : $this->floor->today($company);
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], 'UTC') : $to->subDays(29);
        if ($from->greaterThan($to) || $from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => __('factory_erp::factory.validation.report_period')]);
        }
        $units = $this->floor->subtreeIds($unit);
        $data = match ($report) {
            'pareto' => $this->reports->pareto($company, $units, $from, $to, $filters['place'] ?? 'floor', array_filter($filters)),
            'suppliers' => $this->reports->suppliers($company, $units, $from, $to),
            'dhu' => $this->reports->dhu($company, $units, $from, $to, $filters['line_id'] ?? null),
        };

        return response()->json(['data' => $data, 'meta' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'lines' => $this->lines->of($company, $unit, false)->map(fn ($line) => ['id' => $line->getKey(), 'code' => $line->code, 'name' => $line->name])->values(),
        ]]);
    }
}
