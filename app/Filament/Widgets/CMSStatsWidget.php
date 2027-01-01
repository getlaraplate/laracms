<?php

declare(strict_types=1);

namespace Laraplate\CMS\Filament\Widgets;

use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Laraplate\CMS\Models\Comment;
use Laraplate\CMS\Models\Content;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Models\Modification;
use Override;

/**
 * Editorial work waiting for someone: changes and comments to moderate, contents
 * about to go live and contents about to expire.
 */
final class CMSStatsWidget extends BaseWidget
{
    #[Override]
    protected static ?int $sort = 20;

    #[Override]
    protected ?string $heading = 'CMS';

    #[Override]
    protected static bool $isLazy = true;

    #[Override]
    protected ?string $pollingInterval = null;

    #[Override]
    public static function canView(): bool
    {
        return PanelAbilities::may(ActionEnum::Select, Content::class)
            && PanelAbilities::may(ActionEnum::Select, Comment::class);
    }

    public function getColumns(): array
    {
        return [
            'md' => 4,
        ];
    }

    protected function getStats(): array
    {
        $data = Cache::remember('filament.dashboard.cms_stats', 60, static fn (): array => [
            'pending_contents' => self::pendingModifications(new Content()),
            'pending_comments' => self::pendingModifications(new Comment()),
            'scheduled' => Content::query()->scheduled()->count(),
            'expiring' => Content::query()->expiring()->count(),
        ]);

        return [
            Stat::make(__('cms.widgets.contentsToApprove'), $data['pending_contents'])
                ->description(__('cms.widgets.contentsToApproveHint'))
                ->descriptionIcon('heroicon-o-shield-check')
                ->color($data['pending_contents'] > 0 ? 'warning' : 'gray')
                ->descriptionColor('cms'),
            Stat::make(__('cms.widgets.commentsToModerate'), $data['pending_comments'])
                ->description(__('cms.widgets.commentsToModerateHint'))
                ->descriptionIcon('heroicon-o-chat-bubble-left-right')
                ->color($data['pending_comments'] > 0 ? 'warning' : 'gray')
                ->descriptionColor('cms'),
            Stat::make(__('cms.widgets.scheduled'), $data['scheduled'])
                ->description(__('cms.widgets.scheduledHint'))
                ->descriptionIcon('heroicon-o-calendar-days')
                ->color('info')
                ->descriptionColor('cms'),
            Stat::make(__('cms.widgets.expiringSoon'), $data['expiring'])
                ->description(__('cms.widgets.expiringSoonHint'))
                ->descriptionIcon('heroicon-o-clock')
                ->color($data['expiring'] > 0 ? 'warning' : 'gray')
                ->descriptionColor('cms'),
        ];
    }

    private static function pendingModifications(Content|Comment $model): int
    {
        return Modification::query()
            ->activeOnly()
            ->where('modifiable_type', $model->getMorphClass())
            ->count();
    }
}
