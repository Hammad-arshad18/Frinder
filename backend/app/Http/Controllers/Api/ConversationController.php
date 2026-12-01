<?php

namespace App\Http\Controllers\Api;

use App\Events\MessageReacted;
use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Events\UserTyping;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Jobs\EvaluateTrust;
use App\Jobs\RefreshUserSignals;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\NewMessage;
use App\Services\ContentFilter;
use App\Services\LikesService;
use App\Services\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    public function __construct(private ContentFilter $filter, private Realtime $realtime) {}

    /** GET /conversations — inbox, most recent activity first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user();
        $blocked = $me->blockedUserIds();

        $conversations = Conversation::query()
            ->whereHas('match', fn ($q) => $q
                ->where(fn ($q) => $q->where('user_one_id', $me->id)->orWhere('user_two_id', $me->id))
                ->whereHas('userOne', fn ($q) => $q->visible())
                ->whereHas('userTwo', fn ($q) => $q->visible()))
            ->with(['match.userOne.approvedPhotos', 'match.userTwo.approvedPhotos', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->where('sender_id', '!=', $me->id)
                ->whereNull('read_at')])
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->get()
            ->map(fn (Conversation $c) => $this->withOtherUser($c, $me))
            ->reject(fn (Conversation $c) => $blocked->contains($c->otherUser->id))
            ->values();

        return ConversationResource::collection($conversations);
    }

    /** GET /conversations/unread — total unread for the tab badge, plus the likes-you count. */
    public function unread(Request $request, LikesService $likes): JsonResponse
    {
        $me = $request->user();

        $count = Message::query()
            ->whereNull('read_at')
            ->where('sender_id', '!=', $me->id)
            ->whereHas('conversation.match', fn ($q) => $q
                ->where(fn ($q) => $q->where('user_one_id', $me->id)->orWhere('user_two_id', $me->id)))
            ->count();

        return response()->json(['unread' => $count, 'likes' => $likes->count($me)]);
    }

    public function show(Request $request, Conversation $conversation): ConversationResource
    {
        Gate::authorize('view', $conversation);

        $conversation->load(['match.userOne.photos', 'match.userTwo.photos', 'latestMessage']);

        return new ConversationResource($this->withOtherUser($conversation, $request->user()));
    }

    /**
     * GET /conversations/{id}/messages?before=&after=&limit=
     *  - `before` pages back through history (newest first in the response).
     *  - `after` is for polling: returns only newer messages.
     * `meta.typing` tells the poller whether the other person is typing right now.
     */
    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $data = $request->validate([
            'before' => ['sometimes', 'integer'],
            'after' => ['sometimes', 'integer'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $me = $request->user();
        $limit = $data['limit'] ?? 40;

        $messages = $conversation->messages()
            ->when(isset($data['before']), fn ($q) => $q->where('id', '<', $data['before']))
            ->when(isset($data['after']), fn ($q) => $q->where('id', '>', $data['after']))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $messages->count() > $limit;
        $messages = $messages->take($limit);

        $otherId = $conversation->match->otherUserId($me->id);
        $receipts = $this->receiptsShared($me, $otherId);

        // Read receipts for the other person's last message, so the app can show "Seen".
        $lastReadMine = $receipts
            ? $conversation->messages()
                ->where('sender_id', $me->id)
                ->whereNotNull('read_at')
                ->max('id')
            : null;

        return response()->json([
            'data' => $messages->map(fn (Message $m) => (new MessageResource($m))->hideReceipt(! $receipts)->resolve($request))->values(),
            'meta' => [
                'has_more' => $hasMore,
                'typing' => Cache::has($this->typingKey($conversation->id, $otherId)),
                'last_read_id' => $lastReadMine,
                'can_send' => Gate::allows('send', $conversation),
            ],
        ]);
    }

    /** POST /conversations/{id}/messages {body, client_id?} */
    public function send(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);
        abort_unless(Gate::allows('send', $conversation), 403, 'You can no longer message this person.');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.Message::MAX_LENGTH],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        $me = $request->user();
        $body = trim($data['body']);
        abort_if($body === '', 422, 'Message cannot be empty.');

        // Idempotent retries: same client_id returns the original message.
        if (! empty($data['client_id'])) {
            $existing = Message::where('sender_id', $me->id)->where('client_id', $data['client_id'])->first();
            if ($existing) {
                return response()->json(['data' => (new MessageResource($existing))->resolve($request), 'warning' => null]);
            }
        }

        $flags = $this->filter->inspect($body);

        if ($flags) {
            $recentFlags = Message::where('sender_id', $me->id)
                ->whereNotNull('flagged_at')
                ->where('created_at', '>=', now()->subHour())
                ->count();

            abort_if(
                $recentFlags >= config('frinder.limits.flagged_messages_per_hour'),
                429,
                'Too many messages with links, contact details, money requests or abusive language. Try again later.'
            );
        }

        $message = DB::transaction(function () use ($conversation, $me, $body, $data, $flags) {
            $message = $conversation->messages()->create([
                'sender_id' => $me->id,
                'body' => $body,
                'client_id' => $data['client_id'] ?? null,
                'flagged_at' => $flags ? now() : null,
                'safety_flags' => $flags ?: null,
            ]);

            $conversation->forceFill(['last_message_at' => $message->created_at])->save();

            return $message;
        });

        Cache::forget($this->typingKey($conversation->id, $me->id));
        $message->setRelation('sender', $me);

        $recipientId = $conversation->match->otherUserId($me->id);
        $this->realtime->send(new MessageSent($message, $recipientId));

        User::find($recipientId)?->notify(new NewMessage($message));

        EvaluateTrust::soon($me->id);
        RefreshUserSignals::soon($me->id);

        return response()->json([
            'data' => (new MessageResource($message))->resolve($request),
            'warning' => match (true) {
                (bool) array_intersect($flags, ['money', 'crypto_address']) => 'Frinder will never ask you for money, and nobody on it should either. Keep money out of your chats.',
                (bool) $flags => 'For your safety, be careful sharing links or contact details with people you haven\'t met.',
                default => null,
            },
        ], 201);
    }

    /**
     * POST /conversations/{id}/messages/{messageId}/reaction {reaction: emoji|null}
     * One reaction per message, set by the person who received it; null removes it.
     */
    public function react(Request $request, Conversation $conversation, Message $message): JsonResponse
    {
        Gate::authorize('view', $conversation);
        abort_unless((int) $message->conversation_id === (int) $conversation->id, 404);
        abort_unless(Gate::allows('send', $conversation), 403, 'You can no longer message this person.');

        $data = $request->validate([
            'reaction' => ['present', 'nullable', 'string', Rule::in(Message::REACTIONS)],
        ]);

        $me = $request->user();

        if ((int) $message->sender_id === (int) $me->id) {
            throw ValidationException::withMessages(['reaction' => ['You can\'t react to your own message.']]);
        }

        $message->forceFill(['reaction' => $data['reaction']])->save();

        $this->realtime->send(new MessageReacted($message, $me->id, $conversation->match->otherUserId($me->id)));

        return response()->json(['data' => (new MessageResource($message))->resolve($request)]);
    }

    /** POST /conversations/{id}/read — marks everything the other person sent as read. */
    public function read(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $me = $request->user();
        $unread = $conversation->messages()
            ->where('sender_id', '!=', $me->id)
            ->whereNull('read_at');

        $lastReadId = (clone $unread)->max('id');
        $updated = $unread->update(['read_at' => now()]);

        // Messages are always marked read (the unread badge needs it); "Seen" is only sent on
        // when both people keep read receipts on.
        if ($updated > 0 && $this->receiptsShared($me, $conversation->match->otherUserId($me->id))) {
            $this->realtime->send(new MessagesRead(
                $conversation->id,
                $me->id,
                $conversation->match->otherUserId($me->id),
                (int) $lastReadId,
            ));
        }

        // Clear the matching in-app notifications too.
        $me->unreadNotifications()
            ->where('data', 'like', '%"conversation_id":'.$conversation->id.'%')
            ->where('data', 'like', '%"kind":"message"%')
            ->update(['read_at' => now()]);

        return response()->json(['marked' => $updated]);
    }

    /** POST /conversations/{id}/typing — ephemeral, expires after 5s. */
    public function typing(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $me = $request->user();
        Cache::put($this->typingKey($conversation->id, $me->id), true, now()->addSeconds(5));
        $this->realtime->send(new UserTyping($conversation->id, $me->id, $conversation->match->otherUserId($me->id)));

        return response()->json(['ok' => true]);
    }

    /** "Seen" is reciprocal: it's shared only while both people keep read receipts on. */
    private function receiptsShared(User $me, int $otherId): bool
    {
        return $me->sharesReadReceipts() && (User::find($otherId)?->sharesReadReceipts() ?? true);
    }

    private function typingKey(int $conversationId, int $userId): string
    {
        return "typing:{$conversationId}:{$userId}";
    }

    private function withOtherUser(Conversation $conversation, User $me): Conversation
    {
        $match = $conversation->match;
        $other = $me->otherUser($match);

        if ($other->relationLoaded('approvedPhotos')) {
            $other->setRelation('photos', $other->approvedPhotos);
        }

        $conversation->setRelation('otherUser', $other);

        return $conversation;
    }
}
