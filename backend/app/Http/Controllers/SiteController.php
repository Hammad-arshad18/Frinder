<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\LegalController;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** The public website: the homepage with the Android download, and the legal texts as pages. */
class SiteController extends Controller
{
    public function home(): View
    {
        $android = config('frinder.android');
        $file = public_path($android['apk']);

        return view('site.home', [
            'apkUrl' => asset($android['apk']),
            'apkVersion' => $android['version'],
            'minAndroid' => $android['min_android'],
            // Only shown when the file is really there, so the page never promises a size it can't back up.
            'apkSize' => is_file($file) ? round(filesize($file) / 1048576).' MB' : null,
        ]);
    }

    public function legal(string $doc): View
    {
        abort_unless(isset(LegalController::DOCS[$doc]), 404);

        [$title, $versionKey] = LegalController::DOCS[$doc];

        return view('site.legal', [
            'slug' => $doc,
            'title' => $title,
            'version' => config("frinder.legal.{$versionKey}"),
            'body' => Str::markdown(file_get_contents(resource_path("legal/{$doc}.md")), [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]),
        ]);
    }
}
