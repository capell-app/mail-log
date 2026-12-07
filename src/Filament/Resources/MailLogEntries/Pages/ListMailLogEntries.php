<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries\Pages;

use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Filament\Resources\MailLogEntries\MailLogEntryResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Override;

final class ListMailLogEntries extends ListRecords
{
    /** @return class-string<MailLogEntryResource> */
    #[Override]
    public static function getResource(): string
    {
        return MailLogEntryResource::class;
    }

    /** @return array<string, Tab> */
    #[Override]
    public function getTabs(): array
    {
        $counts = self::getResource()::getEloquentQuery()
            ->reorder()
            ->whereIn('status', [MailLogStatus::Failed, MailLogStatus::Bounced, MailLogStatus::Complained])
            ->groupBy('status')
            ->select('status')->selectRaw('count(*) as aggregate')
            ->pluck('aggregate', 'status');

        $tab = fn (MailLogStatus $status, string $label, string $color): Tab => Tab::make($label)
            ->badge($this->countFor($counts, $status->value) ?: null)
            ->badgeColor($color)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status));

        return [
            'all' => Tab::make(__('capell-mail-log::package.tabs.all')),
            'failed' => $tab(MailLogStatus::Failed, __('capell-mail-log::package.status.failed'), 'danger'),
            'bounced' => $tab(MailLogStatus::Bounced, __('capell-mail-log::package.status.bounced'), 'warning'),
            'complained' => $tab(MailLogStatus::Complained, __('capell-mail-log::package.status.complained'), 'warning'),
        ];
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-mail-log::package.resource.subheading');
    }

    /**
     * @return array<int, mixed>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [];
    }

    /** @param  Collection<array-key, mixed>  $counts */
    private function countFor(Collection $counts, string $key): int
    {
        $value = $counts[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
