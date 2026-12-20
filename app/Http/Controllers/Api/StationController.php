<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Station;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StationController extends Controller
{
    use ApiResponse;

    public function index()
    {
        return $this->success(Station::orderBy('name')->get());
    }

    public function store(Request $request)
    {
        return $this->success(Station::create($this->validated($request)), 201);
    }

    public function update(Request $request, Station $station)
    {
        $station->update($this->validated($request, $station));

        return $this->success($station);
    }

    // Its categories, dishes and open orders are left without a station, so every screen shows them.
    public function destroy(Station $station)
    {
        $station->delete();

        return $this->message('Station deleted');
    }

    private function validated(Request $request, ?Station $station = null): array
    {
        return $request->validate(
            ['name' => ['required', 'string', 'max:60', Rule::unique('stations')->ignore($station)]],
            ['name.unique' => 'There is already a station with this name.'],
        );
    }
}
