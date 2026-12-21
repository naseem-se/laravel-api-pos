<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

// List filters in the address are single values, and ids are whole numbers (BUG-002).
class CheckListFilters
{
    // Lists that are checked by their own request rules.
    private const LISTS = ['keys'];

    public function handle(Request $request, Closure $next)
    {
        foreach ($request->query() as $key => $value) {
            if (is_array($value) && ! in_array($key, self::LISTS, true)) {
                throw ValidationException::withMessages([$key => "The {$key} filter must be a single value."]);
            }
            if (preg_match('/(_id|Id)$/', $key) && $value !== null && $value !== '' && ! ctype_digit((string) $value)) {
                throw ValidationException::withMessages([$key => "The {$key} filter must be a number."]);
            }
        }

        return $next($request);
    }
}
