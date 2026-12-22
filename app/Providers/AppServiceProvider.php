<?php

namespace App\Providers;

use App\Contracts\CustomerNotifier;
use App\Models\Organization;
use App\Models\User;
use App\Services\NullCustomerNotifier;
use App\Support\BrandIcon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Replace with a real SMS or email implementation when a gateway is chosen.
        $this->app->bind(CustomerNotifier::class, NullCustomerNotifier::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->shareBrandIcons();
    }

    /**
     * The page shell links the favicon to the logo the administrator uploaded. A business with no logo
     * keeps the built-in icon. This runs for every page, so it must stay cheap: one small query.
     */
    protected function shareBrandIcons(): void
    {
        View::composer('app', function ($view): void {
            $user = Auth::guard()->hasUser() ? Auth::guard()->user() : null;
            $organization = $user instanceof User ? $user->organization : Organization::query()->withoutGlobalScopes()->orderBy('id')->first();

            $icons = null;
            if ($organization instanceof Organization && ($version = BrandIcon::version($organization)) !== null) {
                $icons = collect(BrandIcon::SIZES)->mapWithKeys(fn (int $size) => [$size => route('brand.icon', $size, false)."?v={$version}"])->all();
            }

            $view->with('brandIcons', $icons);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
