<?php

declare(strict_types=1);

use Capell\MailLog\Filament\Settings\MailLogSettingsSchema;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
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
