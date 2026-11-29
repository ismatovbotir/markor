<?php

namespace App\Providers;

use App\Domain\Aggregation\Models\Aggregation;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductGroup;
use App\Domain\Marking\Models\ImportBatch;
use App\Domain\Marking\Models\MarkingCode;
use App\Domain\Printing\Models\LabelTemplate;
use App\Domain\Printing\Models\Printer;
use App\Models\User;
use App\Policies\AggregationPolicy;
use App\Policies\ImportBatchPolicy;
use App\Policies\LabelTemplatePolicy;
use App\Policies\MarkingCodePolicy;
use App\Policies\PrinterPolicy;
use App\Policies\ProductGroupPolicy;
use App\Policies\ProductPolicy;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // company logo data URIs are cached per request / queue job (scoped), not re-read for every label
        $this->app->scoped(\App\Domain\Printing\Services\LabelImage::class);

        // Markor's own icon set (resources/svg/markor): @svg('markor-home'), same 24px outline grammar as Heroicons
        if (is_dir(resource_path('svg/markor'))) {
            $this->callAfterResolving(\BladeUI\Icons\Factory::class, fn (\BladeUI\Icons\Factory $icons) => $icons->add('markor', [
                'path' => resource_path('svg/markor'), 'prefix' => 'markor',
            ]));
        }
    }

    public function boot(): void
    {
        // https site: every generated link (CSS/JS, routes) is https, even if a request came in over http —
        // otherwise the cached home page could keep http:// assets that browsers block as mixed content
        if (str_starts_with((string) config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        // route middleware re-checked on every Livewire call (a blocked company can't keep working in an open page)
        \Livewire\Livewire::addPersistentMiddleware([\App\Http\Middleware\CompanyRequired::class]);

        // the cached home page shows Marketplace items and label sizes: refresh it when they change
        foreach ([\App\Domain\Offers\Models\Offer::class, \App\Domain\Offers\Models\OfferCategory::class, \App\Domain\Printing\Models\LabelTemplate::class, \App\Domain\Content\Banner::class] as $model) {
            $model::saved(fn () => \App\Support\PageCache::bump());
            $model::deleted(fn () => \App\Support\PageCache::bump());
        }

        \App\Domain\Settings\Setting::applyToConfig();

        Gate::define('admin', fn (User $user) => $user->isAdmin());

        Gate::policy(ProductGroup::class, ProductGroupPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ImportBatch::class, ImportBatchPolicy::class);
        Gate::policy(MarkingCode::class, MarkingCodePolicy::class);
        Gate::policy(Aggregation::class, AggregationPolicy::class);
        Gate::policy(LabelTemplate::class, LabelTemplatePolicy::class);
        Gate::policy(Printer::class, PrinterPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
    }
}
