<?php

namespace App\Http\Controllers;

use App\Assessment\AiUse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/** The owner's pause button for everything that spends Claude tokens. */
class AiUseController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        if ($request->validate(['paused' => ['required', 'boolean']])['paused']) {
            AiUse::pause();
            $message = __('AI use paused. New jobs and replies are kept and wait; no Claude tokens are spent.');
        } else {
            $n = AiUse::resume();
            $message = $n === 0
                ? __('AI use is on again.')
                : __('AI use is on again: :n held :tasks started.', ['n' => $n, 'tasks' => Str::plural('task', $n)]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
