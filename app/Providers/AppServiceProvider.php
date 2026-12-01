<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
use App\Models\SystemSetting;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('*', function ($view) {
            $request = request();
            $settings = $request->attributes->get('clinic.settings');

            if (!is_array($settings)) {
                $defaults = [
                    'clinic_name' => 'Nha Khoa Smile',
                    'clinic_hotline' => '0775 761 388',
                    'clinic_address' => '204 Trần Duy Hưng, Yên Hòa, Cầu Giấy, Hà Nội',
                    'clinic_email' => 'contact@nhakhoasmile.vn',
                    'clinic_website' => 'https://nhakhoasmile.vn',
                    'vat_percentage' => '10',
                    'currency_unit' => 'VNĐ',
                    'bank_id' => 'MB',
                    'bank_account_no' => '',
                    'bank_account_name' => '',
                ];

                try {
                    $stored = SystemSetting::pluck('setting_value', 'setting_key')->toArray();
                    foreach ($defaults as $key => $default) {
                        if (!isset($stored[$key]) || trim((string) $stored[$key]) === '') {
                            $stored[$key] = $default;
                        }
                    }
                    $settings = array_merge($defaults, $stored);
                } catch (\Throwable $exception) {
                    $settings = $defaults;
                }

                $request->attributes->set('clinic.settings', $settings);
            }

            $view->with('clinicSettings', $settings);
            $view->with('clinicHotlineTel', preg_replace('/\D+/', '', (string) $settings['clinic_hotline']));
        });

        // Tự động ép HTTPS khi chạy trên môi trường online/production hoặc proxy (như Railway)
        $isLocalhost = isset($_SERVER['HTTP_HOST']) && in_array(explode(':', $_SERVER['HTTP_HOST'])[0], ['localhost', '127.0.0.1'], true);
        if (!$isLocalhost) {
            URL::forceScheme('https');
        }

        // Tự động đảm bảo file SQLite tồn tại, chạy các migration còn thiếu và chỉ seed khi DB trống hoàn toàn
        if (!$this->app->runningInConsole() && !$this->app->environment('testing')) {
            try {
                if (config('database.default') === 'sqlite') {
                    $sqlitePath = (string) config('database.connections.sqlite.database', '');
                    if ($sqlitePath !== '' && $sqlitePath !== ':memory:') {
                        if (!str_starts_with($sqlitePath, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $sqlitePath)) {
                            $sqlitePath = base_path($sqlitePath);
                            config(['database.connections.sqlite.database' => $sqlitePath]);
                        }
                        if (!file_exists($sqlitePath)) {
                            @mkdir(dirname($sqlitePath), 0755, true);
                            @touch($sqlitePath);
                            \Illuminate\Support\Facades\DB::purge('sqlite');
                        }
                    }
                }

                $migrationFiles = glob(database_path('migrations/*.php')) ?: [];
                sort($migrationFiles);
                $bootstrapCacheKey = 'dcms_auto_migrated_' . md5(implode('|', array_map('basename', $migrationFiles)));

                $alreadyBootstrapped = false;
                try {
                    $alreadyBootstrapped = (bool) \Illuminate\Support\Facades\Cache::get($bootstrapCacheKey);
                } catch (\Throwable $cacheException) {
                    $alreadyBootstrapped = false;
                }

                if (!$alreadyBootstrapped) {
                    // Luôn chạy các migration còn thiếu (an toàn & idempotent trên DB đã có dữ liệu)
                    \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

                    $hasUsersTable = \Illuminate\Support\Facades\Schema::hasTable('users');
                    $hasDoctorsTable = \Illuminate\Support\Facades\Schema::hasTable('doctors');

                    // Chỉ seed khi cả bảng users lẫn doctors đều rỗng để KHÔNG BAO GIỜ ghi đè DB đã có dữ liệu
                    if ($hasUsersTable && $hasDoctorsTable && \App\Models\User::count() === 0 && \App\Models\Doctor::count() === 0) {
                        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--force' => true]);
                    }

                    if ($hasUsersTable && \App\Models\User::count() > 0) {
                        try {
                            \Illuminate\Support\Facades\Cache::put($bootstrapCacheKey, true, now()->addDay());
                        } catch (\Throwable $cacheException) {
                            // Bỏ qua nếu bảng cache chưa sẵn sàng
                        }
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Auto-bootstrap skipped: ' . $e->getMessage());
            }
        }
    }
}
