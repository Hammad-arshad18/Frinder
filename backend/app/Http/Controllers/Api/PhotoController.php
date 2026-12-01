<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Jobs\EvaluateTrust;
use App\Models\Photo;
use App\Services\ModerationService;
use App\Services\PhotoProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PhotoController extends Controller
{
    public function __construct(
        private PhotoProcessor $processor,
        private ModerationService $moderation,
    ) {}

    /**
     * POST /profile/photos — multipart `image` (jpeg/png/webp ≤ 10 MB; the app converts HEIC to JPEG first).
     * `url` is still accepted for one release so older app builds keep working.
     */
    public function store(Request $request): UserResource
    {
        $user = $request->user();

        $request->validate([
            'image' => [
                'required_without:url',
                'file',
                'mimes:jpeg,jpg,png,webp',
                'max:'.config('frinder.photos.max_upload_kb'),
            ],
            'url' => ['required_without:image', 'url', 'max:2048'],
        ]);

        if ($user->photos()->count() >= Photo::MAX_PER_USER) {
            throw ValidationException::withMessages([
                'image' => ['You can have up to '.Photo::MAX_PER_USER.' photos. Remove one first.'],
            ]);
        }

        if ($request->hasFile('image')) {
            $photo = $this->processor->store($user, $request->file('image'));
            $this->moderation->screenUpload($photo);
            EvaluateTrust::soon($user->id); // re-check for photos already used by another account
        } else {
            $user->photos()->create([
                'url' => $request->input('url'),
                'position' => (int) $user->photos()->max('position') + 1,
                'status' => config('frinder.photos.auto_approve') ? Photo::STATUS_APPROVED : Photo::STATUS_PENDING,
            ]);
        }

        return new UserResource($user->load('photos'));
    }

    public function destroy(Request $request, Photo $photo): UserResource
    {
        Gate::authorize('delete', $photo);

        $photo->delete();
        $this->normalisePositions($request->user()->photos()->pluck('id')->all());

        return new UserResource($request->user()->load('photos'));
    }

    /** POST /profile/photos/reorder {ids: [..]} — first id becomes the primary photo. */
    public function reorder(Request $request): UserResource
    {
        $user = $request->user();
        $owned = $user->photos()->pluck('id')->all();

        $data = $request->validate([
            'ids' => ['required', 'array', 'size:'.count($owned)],
            'ids.*' => ['integer', 'distinct', Rule::in($owned)],
        ]);

        $this->normalisePositions($data['ids']);

        return new UserResource($user->load('photos'));
    }

    /**
     * GET /media/photos/{photo}/{size} (signed). Approved photos are visible to anyone holding a
     * valid signed link; pending/rejected ones are only reachable via links minted for the owner.
     */
    public function serve(Request $request, Photo $photo, string $size): Response
    {
        abort_unless(in_array($size, Photo::SIZES, true) && $photo->isUploaded(), 404);

        $path = $photo->pathFor($size);
        $disk = Storage::disk($photo->disk);

        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** @param list<int> $ids */
    private function normalisePositions(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            foreach (array_values($ids) as $i => $id) {
                Photo::whereKey($id)->update(['position' => $i + 1]);
            }
        });
    }
}
