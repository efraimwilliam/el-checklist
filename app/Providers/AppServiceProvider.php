<?php

namespace App\Providers;

use App\Checklists\ChecklistSettings;
use App\Enums\Role;
use App\Models\ChatThread;
use App\Models\ChronologyReport;
use App\Models\Employee;
use App\Models\GuestRequest;
use App\Models\RoomIssue;
use App\Models\User;
use App\Observers\AuditObserver;
use App\Policies\ChatThreadPolicy;
use App\Policies\ChronologyReportPolicy;
use App\Policies\GuestRequestPolicy;
use App\Policies\RoomIssuePolicy;
use App\Push\AppPushNotifier;
use App\Push\AppPushSender;
use App\Push\FcmSender;
use App\Push\PushSender;
use App\Push\WebPushSender;
use App\Requests\RequestKinds;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ChecklistSettings::class);
        $this->app->scoped(RequestKinds::class);
    }

    public function boot(): void
    {
        if ($this->app->isProduction() && ! config('attendance.verify_tls')) {
            throw new RuntimeException('ATTENDANCE_API_VERIFY_TLS tidak boleh false di produksi.');
        }

        // Token aplikasi Android ikut batas diam sesi web: tidak dipakai lebih lama dari session.lifetime = tidak berlaku.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valid) => $valid
            && ($token->last_used_at ?? $token->created_at)->gt(now()->subMinutes((int) config('session.lifetime'))));

        // Log aplikasi: setiap perubahan data utama dicatat otomatis (lihat AuditObserver).
        foreach (AuditObserver::MODELS as $model) {
            $model::observe(AuditObserver::class);
        }

        // Batas kasar per IP untuk form login; kunci per username + IP ada di AttendanceLoginController.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // Mengisi checklist (GM hanya melihat dan mereview) dan melihat daftar / riwayat checklist.
        Gate::define('fill-checklists', fn (User $user) => $user->canUseApp() && $user->role !== Role::Gm);
        Gate::define('view-checklists', fn (User $user) => $user->canUseApp() && $user->role !== Role::Staff);
        // Fitur yang bisa dimatikan Administrator (Pengaturan > Fitur); rutenya ditutup EnsureFeatureEnabled.
        $feature = fn (string $key, ?User $user = null) => app(ChecklistSettings::class)->featureEnabled($key, $user);
        Gate::define('reports', fn (User $user) => Gate::forUser($user)->allows('view-checklists') && $feature('laporan', $user));
        // Memilih tugas per pegawai Absensi: Administrator & HR (semua departemen) dan HOD (departemen yang ditugaskan). Tidak untuk diri sendiri, kecuali Administrator.
        Gate::define('manage-team-tasks', fn (User $user) => $user->canUseApp() && $user->role->managesOthers());
        Gate::define('assign-tasks', fn (User $actor, Employee $target) => Gate::forUser($actor)->allows('manage-team-tasks')
            && $target->is_active
            && $target->department_id !== null
            && ($target->id !== $actor->employee_id || $actor->role->overridesReview())
            && $actor->canAccessDepartment($target->department_id));
        // Kendala kamar: semua pengguna berakses (termasuk Staff Front Office) boleh mencatat dan melihat yang menjadi bagiannya; hak per kendala ada di RoomIssuePolicy.
        Gate::define('room-issues', fn (User $user) => $user->canUseApp() && $feature('kendala', $user));
        Gate::policy(RoomIssue::class, RoomIssuePolicy::class);
        // Permintaan tamu: semua pengguna berakses; hak per permintaan ada di GuestRequestPolicy.
        Gate::define('guest-requests', fn (User $user) => $user->canUseApp() && $feature('permintaan', $user));
        Gate::policy(GuestRequest::class, GuestRequestPolicy::class);
        // Notifikasi obrolan (Web Push): pengirim bisa diganti di tes.
        $this->app->bind(PushSender::class, WebPushSender::class);
        // Notifikasi aplikasi Android (Firebase) untuk kendala / permintaan baru, dikirim sesudah jawaban (lihat AppPushNotifier).
        $this->app->bind(AppPushSender::class, FcmSender::class);
        $this->app->scoped(AppPushNotifier::class);
        RoomIssue::created(function (RoomIssue $issue) {
            if ($issue->source !== 'whatsapp') { // tanpa return: jawaban false menghentikan pendengar berikutnya
                app(AppPushNotifier::class)->queue('kendala', $issue->id);
            }
        });
        GuestRequest::created(function (GuestRequest $request) {
            if ($request->source !== 'whatsapp') { // tanpa return: jawaban false menghentikan pendengar berikutnya
                app(AppPushNotifier::class)->queue('permintaan', $request->id);
            }
        });
        // Chronology Report (laporan kejadian tamu): semua pengguna berakses boleh membuat; hak per laporan ada di ChronologyReportPolicy.
        Gate::define('chronology-reports', fn (User $user) => $user->canUseApp() && $feature('chronology', $user));
        Gate::policy(ChronologyReport::class, ChronologyReportPolicy::class);
        // Kartu di grup Telegram (bila bot dikonfigurasi): satu kartu per permintaan / kendala baru, diperbarui tempat statusnya berubah.
        RoomIssue::created(function (RoomIssue $issue) {
            if ($issue->source !== 'whatsapp') { // tanpa return: jawaban false menghentikan pendengar berikutnya
                app(\App\Telegram\TelegramNotifier::class)->post($issue);
            }
        });
        GuestRequest::created(function (GuestRequest $request) {
            if ($request->source !== 'whatsapp') { // fungsi tanpa return: jawaban false menghentikan pendengar berikutnya
                app(\App\Telegram\TelegramNotifier::class)->post($request);
            }
        });
        \App\Models\LostItem::created(function (\App\Models\LostItem $item) {
            if ($item->source !== 'whatsapp') {
                app(\App\Telegram\TelegramNotifier::class)->post($item);
            }
        });
        // Obrolan pekerjaan: hanya bila Administrator menyalakannya (Pengaturan); hak per percakapan ada di ChatThreadPolicy.
        Gate::define('chat', fn (User $user) => $user->canUseApp() && $feature('obrolan', $user));
        Gate::policy(ChatThread::class, ChatThreadPolicy::class);
        // Barang tertinggal (menu Operasional; dicatat juga dari obrolan dan bot Telegram): semua pengguna berakses boleh mencatat dan memperbarui.
        Gate::define('lost-found', fn (User $user) => $user->canUseApp() && $feature('tertinggal', $user));
        Gate::define('manage-tasks', fn (User $user) => $user->canUseApp() && in_array($user->role, [Role::Admin, Role::Hr], true));
        Gate::define('manage-access', fn (User $user) => $user->canUseApp() && $user->isAdmin());
    }
}
