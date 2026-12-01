<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Public legal texts, served as Markdown for the app to render. */
class LegalController extends Controller
{
    /** slug => [title, config key of its version]. Also rendered as web pages by SiteController. */
    public const DOCS = [
        'terms' => ['Terms of Service', 'terms_version'],
        'privacy' => ['Privacy Policy', 'privacy_version'],
        'guidelines' => ['Community Guidelines', 'terms_version'],
        'safety' => ['Dating Safety Tips', 'terms_version'],
    ];

    public function show(string $doc): JsonResponse
    {
        abort_unless(isset(self::DOCS[$doc]), 404);

        [$title, $versionKey] = self::DOCS[$doc];

        return response()->json([
            'slug' => $doc,
            'title' => $title,
            'version' => config("frinder.legal.{$versionKey}"),
            'body' => file_get_contents(resource_path("legal/{$doc}.md")),
        ]);
    }
}
