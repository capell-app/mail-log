<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Settings;

use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Admin\Filament\Support\HelperText;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Override;

final class MailLogSettingsSchema implements HasSchema
{
    #[Override]
    public static function make(Schema $configurator): array
    {
        return [
            Grid::make(2)
                ->columnSpanFull()
                ->schema([
                    HelperText::apply(
                        Toggle::make('enabled')
                            ->label(__('capell-mail-log::settings.enabled')),
                        __('capell-mail-log::settings.enabled_helper'),
                        translate: false,
                    ),
                    TextInput::make('retention_days')
                        ->label(__('capell-mail-log::settings.retention_days'))
                        ->helperText(__('capell-mail-log::settings.retention_days_helper'))
                        ->integer()
                        ->required()
                        ->minValue(1)
                        ->maxValue(3650)
                        ->suffix(__('capell-admin::form.days')),
                ]),
        ];
    }
}
