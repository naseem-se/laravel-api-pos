<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportsService;
use App\Support\BusinessTime;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReportsController extends Controller
{
    use ApiResponse;

    public function __construct(protected ReportsService $reportsService) {}

    public function summary(Request $request)
    {
        return response()->json([
            'success' => true,
            'summary' => $this->reportsService->summary(...$this->period($request)),
        ]);
    }

    public function today()
    {
        return $this->success($this->reportsService->today());
    }

    public function export(Request $request)
    {
        set_time_limit(300); // a busy year takes about a minute

        return response()->streamJson([
            'success' => true,
            'rows' => $this->reportsService->exportRows(...$this->period($request)),
        ]);
    }

    public function tax(Request $request)
    {
        return $this->success($this->reportsService->tax(...$this->period($request)));
    }

    public function cashiers(Request $request)
    {
        return $this->success($this->reportsService->cashiers(...$this->period($request)));
    }

    public function stock(Request $request)
    {
        return $this->success($this->reportsService->stock(...$this->period($request)));
    }

    /** Either `from` and `to` (local dates, both included) or the last `days` days. */
    protected function period(Request $request): array
    {
        $request->validate([
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if (! $request->filled('from')) {
            return [BusinessTime::startOfDay(min(366, max(1, $request->integer('days', 30))) - 1), BusinessTime::startOfDay(-1)];
        }

        $from = Carbon::parse($request->query('from'), config('app.business_timezone'));
        $end = Carbon::parse($request->query('to'), config('app.business_timezone'))->addDay();
        if ($from->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['to' => 'Choose a period of one year or less.']);
        }

        return [$from->utc(), $end->utc()];
    }
}