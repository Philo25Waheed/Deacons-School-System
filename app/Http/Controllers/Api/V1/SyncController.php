<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use App\Services\AppReleaseService;
use App\Services\CopticLiturgicalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncController extends Controller
{
    public function __construct(private readonly AppReleaseService $releaseService) {}

    /**
     * Return a scoped, read-only bootstrap sync payload for the authenticated user.
     */
    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user();
        $platform = strtolower((string) $request->query('platform', AppRelease::PLATFORM_ANDROID));
        $currentCode = max(0, (int) $request->query('version_code', 0));

        $notifications = [];
        $unreadCount = 0;
        if (Schema::hasTable('notifications')) {
            try {
                $unreadCount = (int) DB::table('notifications')
                    ->where('user_id', $user->id)
                    ->where('is_read', 0)
                    ->count();

                $notifications = DB::table('notifications')
                    ->select(['id', 'title', 'message', 'is_read', 'created_at'])
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit(20)
                    ->get()
                    ->all();
            } catch (Throwable $e) {
                $notifications = [];
            }
        }

        $announcements = [];
        if (Schema::hasTable('announcements')) {
            try {
                $announcements = DB::table('announcements')
                    ->select(['id', 'title', 'content', 'target_role', 'created_at'])
                    ->where(function ($query) use ($user) {
                        $query->where('target_role', 'all')
                            ->orWhere('target_role', $user->role);
                    })
                    ->orderByDesc('id')
                    ->limit(15)
                    ->get()
                    ->all();
            } catch (Throwable $e) {
                $announcements = [];
            }
        }

        return response()->json([
            'status' => 'success',
            'synced_at' => now()->toIso8601String(),
            'user' => $user->only([
                'id', 'full_name', 'role', 'status', 'church_name',
                'deacon_rank', 'stage_id', 'grade_id', 'class_id',
                'points_balance', 'profile_pic',
            ]),
            'unread_notifications_count' => $unreadCount,
            'notifications' => $notifications,
            'announcements' => $announcements,
            'liturgical' => CopticLiturgicalService::getDetails(),
            'version_check' => $this->releaseService->checkVersion(
                in_array($platform, [AppRelease::PLATFORM_ANDROID, AppRelease::PLATFORM_IOS, AppRelease::PLATFORM_PWA], true)
                    ? $platform
                    : AppRelease::PLATFORM_ANDROID,
                $currentCode
            ),
        ]);
    }

    /**
     * Return incremental updates since a client ISO8601 timestamp on resume / reconnect.
     */
    public function changes(Request $request): JsonResponse
    {
        $user = $request->user();
        $sinceRaw = $request->query('since');
        $since = null;
        if (is_string($sinceRaw) && $sinceRaw !== '') {
            try {
                $since = now()->parse($sinceRaw)->toDateTimeString();
            } catch (Throwable $e) {
                $since = null;
            }
        }

        $newNotifications = [];
        $unreadCount = 0;
        if (Schema::hasTable('notifications')) {
            try {
                $unreadCount = (int) DB::table('notifications')
                    ->where('user_id', $user->id)
                    ->where('is_read', 0)
                    ->count();

                $notifQuery = DB::table('notifications')
                    ->select(['id', 'title', 'message', 'is_read', 'created_at'])
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit(25);

                if ($since !== null) {
                    $notifQuery->where('created_at', '>', $since);
                }
                $newNotifications = $notifQuery->get()->all();
            } catch (Throwable $e) {
                $newNotifications = [];
            }
        }

        $newAnnouncements = [];
        if (Schema::hasTable('announcements')) {
            try {
                $annQuery = DB::table('announcements')
                    ->select(['id', 'title', 'content', 'target_role', 'created_at'])
                    ->where(function ($query) use ($user) {
                        $query->where('target_role', 'all')
                            ->orWhere('target_role', $user->role);
                    })
                    ->orderByDesc('id')
                    ->limit(15);

                if ($since !== null) {
                    $annQuery->where('created_at', '>', $since);
                }
                $newAnnouncements = $annQuery->get()->all();
            } catch (Throwable $e) {
                $newAnnouncements = [];
            }
        }

        return response()->json([
            'status' => 'success',
            'synced_at' => now()->toIso8601String(),
            'points_balance' => (int) ($user->points_balance ?? 0),
            'unread_notifications_count' => $unreadCount,
            'notifications' => $newNotifications,
            'announcements' => $newAnnouncements,
        ]);
    }
}
