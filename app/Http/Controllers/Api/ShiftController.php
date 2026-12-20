<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShiftResource;
use App\Models\CashMovement;
use App\Models\Shift;
use App\Services\ShiftService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShiftController extends Controller
{
    use ApiResponse;

    private const MONEY = ['required', 'numeric', 'decimal:0,2', 'max:99999999'];

    public function __construct(protected ShiftService $shiftService) {}

    public function index(Request $request)
    {
        $shifts = $this->shiftService->list(['open' => $request->boolean('open'), 'per_page' => $request->query('per_page')], $request->user());

        return $this->success(ShiftResource::collection($shifts));
    }

    public function current(Request $request)
    {
        $shift = $this->shiftService->drawerFor($request->user());

        return $this->success($shift ? new ShiftResource($this->shiftService->find($shift, $request->user())) : null);
    }

    public function show(Request $request, Shift $shift)
    {
        return $this->success(new ShiftResource($this->shiftService->find($shift, $request->user())));
    }

    public function store(Request $request)
    {
        $data = $request->validate(['opening_cash' => [...self::MONEY, 'min:0']]);

        return $this->success(new ShiftResource($this->shiftService->open((float) $data['opening_cash'], $request->user())), 201);
    }

    public function move(Request $request, Shift $shift)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(CashMovement::TYPES)],
            'amount' => [...self::MONEY, 'gt:0'],
            'reason' => ['required', 'string', 'max:255'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ]);

        return $this->success(new ShiftResource($this->shiftService->move($shift, $data, $request->user())));
    }

    public function close(Request $request, Shift $shift)
    {
        $data = $request->validate([
            'counted_cash' => [...self::MONEY, 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->success(new ShiftResource(
            $this->shiftService->close($shift, (float) $data['counted_cash'], $data['notes'] ?? null, $request->user()),
        ));
    }
}
