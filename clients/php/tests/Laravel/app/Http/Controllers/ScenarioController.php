<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ScenarioController extends Controller
{
    /**
     * S3: search a fixed list of 200 items.
     */
    public function search(Request $request): JsonResponse
    {
        $items = collect(range(1, 200))
            ->map(fn (int $i) => 'Item '.Str::padLeft($i, 3, '0'))
            ->filter(fn (string $item) => $request->filled('q') && str_contains($item, $request->string('q')))
            ->values();

        return response()->json($items);
    }

    /**
     * S6: validate a 20-field form; the benchmark submits values that always fail.
     */
    public function submit(Request $request): RedirectResponse
    {
        $request->validate(
            collect(range(1, 20))->mapWithKeys(fn (int $i) => ["f{$i}" => ['required', 'string', 'min:3']])->all()
        );

        return back()->with('status', 'Saved');
    }
}
