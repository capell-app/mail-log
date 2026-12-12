<?php

declare(strict_types=1);

use Capell\MailLog\Filament\Settings\MailLogSettingsSchema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

it('offers the retention setting with a lower bound of one day', function (): void {
    // Catches: a zero or negative retention that would make the clean-up delete every row.
    $grid = MailLogSettingsSchema::make(Schema::make())[0] ?? null;

    if (! $grid instanceof Grid) {
        throw new UnexpectedValueException('The mail log settings schema no longer starts with a grid.');
    }

    $children = $grid->getDefaultChildComponents();

    if (! is_array($children)) {
        throw new UnexpectedValueException('The mail log settings grid no longer lists its fields directly.');
    }

    $retention = collect($children)->first(static fn (mixed $component): bool => $component instanceof TextInput && $component->getName() === 'retention_days');

    expect($retention)->toBeInstanceOf(TextInput::class)
        ->and($retention instanceof TextInput ? $retention->getMinValue() : null)->toBe(1);
});

it('keeps the recording switch in the collapsed Advanced section', function (): void {
    // Catches: the switch disappearing (sites that turned recording off would start storing rows) or losing the key the Settings search uses to mark Advanced results.
    $advanced = MailLogSettingsSchema::make(Schema::make())[1] ?? null;

    if (! $advanced instanceof Section) {
        throw new UnexpectedValueException('The mail log settings schema no longer ends with the Advanced section.');
    }

    $children = $advanced->getDefaultChildComponents();

    if (! is_array($children)) {
        throw new UnexpectedValueException('The mail log Advanced section no longer lists its fields directly.');
    }

    expect($advanced->getKey(isAbsolute: false))->toBe('advanced')
        ->and($advanced->isCollapsed())->toBeTrue()
        ->and(collect($children)->contains(static fn (mixed $component): bool => $component instanceof Toggle && $component->getName() === 'enabled'))->toBeTrue();
});
