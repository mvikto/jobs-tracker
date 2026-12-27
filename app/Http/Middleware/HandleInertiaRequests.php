<?php

namespace App\Http\Middleware;

use App\Activity\BackgroundActivity;
use App\Clippy\PageCoder;
use App\Models\AppSetting;
use App\Models\MailMessage;
use App\Models\PageChange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'repliesNeedingYou' => fn () => $request->user() === null ? 0 : MailMessage::needingOwner()->count(),
            // What runs in the background, whether AI use is paused, and whether the paperclip is shown.
            // Also with partial reloads: it carries the version that the page's data belongs to.
            'activity' => Inertia::always(fn () => $request->user() === null ? null : BackgroundActivity::current()),
            'clippy' => fn () => $request->user() !== null && AppSetting::current()->clippy_enabled,
            // What Clippy changed on the pages. Not on the page that lists these changes: it must always work.
            'pageChanges' => fn () => $request->user() === null || $request->routeIs('appearance.edit')
                ? [] : PageChange::applied($request->user())->get()->map(PageCoder::row(...)),
            // Pinned open, until the owner unpins it: then the side panel comes out with the pointer at the left edge.
            'sidebarOpen' => $request->cookie('sidebar_state') !== 'false',
        ];
    }
}
