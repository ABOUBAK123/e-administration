<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\AppSetting;
use App\Models\IssuingAdministration;
use App\Models\RecipientAdministration;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    private const ONLINE_TTL_SECONDS = 300;

    /** Salons communs : cloisonnés par administration (voir storageRoom). */
    private const GROUP_ROOMS = ['general', 'annonces', 'documents', 'signatures', 'workflows'];

    private function onlineKey(string $userId): string
    {
        return 'chat:online:' . $userId;
    }

    private function touchOnline(string $userId): void
    {
        Cache::put($this->onlineKey($userId), true, now()->addSeconds(self::ONLINE_TTL_SECONDS));
    }

    private function isUserOnline(string $userId): bool
    {
        return Cache::has($this->onlineKey($userId));
    }

    private function chatEnabled(): bool
    {
        $s = AppSetting::where('key', 'chat_enabled')->first();
        return $s ? (bool)$s->value : true;
    }

    private function chatScope(): string
    {
        $s = AppSetting::where('key', 'chat_scope')->first();
        return $s ? $s->value : 'all';
    }

    /** Administration de l'utilisateur (portée par son profil). */
    private function administrationIdOf(User $user): ?string
    {
        $id = $user->profile_id ? $user->profile?->administration_id : null;

        return $id ? (string) $id : null;
    }

    /** Utilisateurs que $me peut contacter selon le périmètre du chat (hors lui-même). */
    private function contactsQuery(User $me)
    {
        $query = User::query()->with('profile:id,administration_id,administration_type')
            ->where('id', '!=', $me->id)
            ->where('status', 'active');

        $adminId = $this->administrationIdOf($me);
        if ($this->chatScope() === 'same_admin' && $adminId) {
            $query->whereHas('profile', fn ($q) => $q->where('administration_id', $adminId));
        }

        return $query;
    }

    private function administrationNames(iterable $users): array
    {
        $names = [];
        $byType = ['recipient' => [], 'other' => []];
        foreach ($users as $u) {
            $p = $u->profile;
            if ($p && $p->administration_id) {
                $byType[$p->administration_type === 'recipient' ? 'recipient' : 'other'][] = $p->administration_id;
            }
        }
        if ($byType['other']) {
            $names += IssuingAdministration::whereIn('id', array_unique($byType['other']))->pluck('name', 'id')->toArray();
        }
        if ($byType['recipient']) {
            $names += RecipientAdministration::whereIn('id', array_unique($byType['recipient']))->pluck('name', 'id')->toArray();
        }

        return $names;
    }

    private function userPayload(User $u, array $adminNames, string $meId): array
    {
        $adminId = $u->profile?->administration_id;

        return [
            'id'       => $u->id,
            'name'     => $u->name,
            'initials' => strtoupper(substr($u->name, 0, 2)),
            'role'     => $u->role ?? 'user',
            'online'   => $this->isUserOnline((string) $u->id),
            'is_me'    => (string) $u->id === $meId,
            'administration_id'   => $adminId,
            'administration_name' => $adminNames[$adminId] ?? 'Sans administration',
        ];
    }

    /**
     * Salon réellement stocké : les salons communs sont propres à l'administration de l'utilisateur,
     * les conversations directes ne sont accessibles qu'à leurs deux participants.
     * Retourne null si le salon demandé n'est pas autorisé.
     *
     * @return array{storage:string, type:string, recipient:?string}|null
     */
    private function resolveRoom(User $me, string $room): ?array
    {
        if (in_array($room, self::GROUP_ROOMS, true)) {
            $adminId = $this->administrationIdOf($me);

            return ['storage' => $adminId ? $room . '@' . $adminId : $room, 'type' => 'group', 'recipient' => null];
        }

        if (preg_match('/^dm_([^_]+)_([^_]+)$/', $room, $m)) {
            $myId = (string) $me->id;
            if ($m[1] === $m[2] || !in_array($myId, [$m[1], $m[2]], true)) {
                return null;
            }
            $other = $m[1] === $myId ? $m[2] : $m[1];
            $sorted = [$m[1], $m[2]];
            sort($sorted);

            return ['storage' => 'dm_' . implode('_', $sorted), 'type' => 'direct', 'recipient' => $other];
        }

        return null;
    }

    private function messagePayload(ChatMessage $m, string $logicalRoom, string $meId): array
    {
        return [
            'id'       => $m->id,
            'sender_id'=> $m->sender_id,
            'name'     => $m->sender_name,
            'initials' => $m->sender_initials,
            'text'     => $m->text,
            'room'     => $logicalRoom,
            'type'     => $m->type,
            'time'     => $m->created_at?->format('H:i'),
            'ts'       => $m->created_at?->toISOString(),
            'mine'     => (string) $m->sender_id === $meId,
        ];
    }

    public function index()
    {
        abort_unless($this->chatEnabled(), 403, 'Le chat est désactivé par l\'administrateur.');
        $me = Auth::user();
        if ($me) {
            $this->touchOnline((string) $me->id);
        }
        return view('chat.index', [
            'chatScope' => $this->chatScope(),
        ]);
    }

    /** Contacts du chat direct : tous les utilisateurs actifs du périmètre, connectés en premier. */
    public function users(Request $request)
    {
        $me = Auth::user();
        $this->touchOnline((string) $me->id);

        $contacts = $this->contactsQuery($me)->orderBy('name')->limit(500)->get();
        $adminNames = $this->administrationNames($contacts);

        $users = $contacts
            ->map(fn (User $u) => $this->userPayload($u, $adminNames, (string) $me->id))
            ->sortBy([['online', 'desc'], ['name', 'asc']])
            ->values();

        return response()->json($users);
    }

    /** Liste des utilisateurs en ligne groupés par administration */
    public function onlineByAdministration(Request $request)
    {
        $me = Auth::user();
        $this->touchOnline((string) $me->id);

        $contacts = $this->contactsQuery($me)->orderBy('name')->get()
            ->prepend($me->loadMissing('profile:id,administration_id,administration_type'))
            ->filter(fn (User $u) => $this->isUserOnline((string) $u->id));

        $adminNames = $this->administrationNames($contacts);

        $grouped = $contacts
            ->map(fn (User $u) => $this->userPayload($u, $adminNames, (string) $me->id))
            ->groupBy(fn ($u) => ($u['administration_id'] ?? 'none') . '|' . $u['administration_name'])
            ->map(function ($users, $groupKey) {
                [$administrationId, $administrationName] = explode('|', $groupKey, 2);
                return [
                    'administration_id' => $administrationId === 'none' ? null : $administrationId,
                    'administration_name' => $administrationName,
                    'count' => $users->count(),
                    'users' => $users->values(),
                ];
            })
            ->sortBy('administration_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json($grouped);
    }

    /** Messages d'un salon ou d'une conversation directe */
    public function messages(Request $request)
    {
        abort_unless($this->chatEnabled(), 403);
        $me = Auth::user();
        $this->touchOnline((string) $me->id);

        $room = (string) $request->get('room', 'general');
        $resolved = $this->resolveRoom($me, $room);
        abort_if($resolved === null, 403, 'Conversation non autorisée.');

        $since = $request->get('since'); // timestamp pour polling

        $q = ChatMessage::where('room', $resolved['storage'])
            ->orderBy('created_at', 'asc');

        if ($since) {
            $q->where('created_at', '>', $since);
        } else {
            $q->latest('created_at')->take(60)->reorder('created_at', 'asc');
        }

        $messages = $q->get()->map(fn ($m) => $this->messagePayload($m, $room, (string) $me->id));

        return response()->json($messages);
    }

    /** Envoyer un message */
    public function send(Request $request)
    {
        abort_unless($this->chatEnabled(), 403);

        $request->validate([
            'text' => 'required|string|max:2000',
            'room' => 'nullable|string|max:255',
        ]);

        $user = Auth::user();
        $this->touchOnline((string) $user->id);
        $room = (string) $request->get('room', 'general');

        $resolved = $this->resolveRoom($user, $room);
        abort_if($resolved === null, 403, 'Conversation non autorisée.');

        $recipientId = $resolved['recipient'];
        if ($recipientId !== null && !$this->contactsQuery($user)->whereKey($recipientId)->exists()) {
            abort(403, 'Ce destinataire n\'est pas joignable.');
        }

        $message = ChatMessage::create([
            'id'              => Str::uuid(),
            'sender_id'       => $user->id,
            'sender_name'     => $user->name,
            'sender_initials' => strtoupper(substr($user->name, 0, 2)),
            'recipient_id'    => $recipientId,
            'text'            => $request->text,
            'room'            => $resolved['storage'],
            'type'            => $resolved['type'],
        ]);

        // Notifier le destinataire d'un message direct
        NotificationService::chatMessageReceived($message, $user->name);

        return response()->json(array_merge(
            $this->messagePayload($message, $room, (string) $user->id),
            ['time' => now()->format('H:i'), 'ts' => now()->toISOString(), 'mine' => true]
        ), 201);
    }

    public function heartbeat()
    {
        abort_unless($this->chatEnabled(), 403);
        $me = Auth::user();
        $this->touchOnline((string) $me->id);

        return response()->json([
            'ok' => true,
            'online_until' => now()->addSeconds(self::ONLINE_TTL_SECONDS)->toISOString(),
        ]);
    }
}
