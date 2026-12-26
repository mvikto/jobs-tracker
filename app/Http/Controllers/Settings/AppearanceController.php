<?php

namespace App\Http\Controllers\Settings;

use App\Clippy\PageCoder;
use App\Http\Controllers\Controller;
use App\Models\PageChange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Themes, Clippy, and what Clippy changed on the pages. Those changes never apply here, so all can be undone. */
class AppearanceController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Appearance', [
            'changes' => fn () => PageChange::where('user_id', $request->user()->id)->where('once', false)->latest('id')
                ->get()->map(PageCoder::row(...)),
        ]);
    }
}
