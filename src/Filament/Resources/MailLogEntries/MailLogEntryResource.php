<?php

declare(strict_types=1);

namespace Capell\MailLog\Filament\Resources\MailLogEntries;

use BackedEnum;
use Capell\Core\Facades\CapellCore;
use Capell\MailLog\Filament\Clusters\MailLogCluster;
use Capell\MailLog\Filament\Resources\MailLogEntries\Pages\ListMailLogEntries;
use Capell\MailLog\Filament\Resources\MailLogEntries\Pages\ViewMailLogEntry;
use Capell\MailLog\Filament\Resources\MailLogEntries\Schemas\MailLogEntryInfolist;
use Capell\MailLog\Filament\Resources\MailLogEntries\Tables\MailLogEntriesTable;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Providers\MailLogServiceProvider;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A read-only list of outgoing mail. Rows are written only by the mailer listeners, the provider
 * webhook, the retention clean-up and privacy erasure.
 */
final class MailLogEntryResource extends Resource
{
    protected static ?string $cluster = MailLogCluster::class;

    protected static ?string $slug = 'messages';

    protected static ?string $model = MailLogEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Envelope;

    protected static ?string $recordTitleAttribute = 'subject';

    protected static bool $isGloballySearchable = false;

    protected static ?int $navigationSort = 60;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return MailLogEntryInfolist::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return MailLogEntriesTable::configure($table);
    }

    #[Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDeleteAny(): bool
    {
        return false;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-mail-log::package.resource.navigation');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-mail-log::package.resource.singular');
    }

    /** Filament title-cases this for the page heading and breadcrumb; the labels are already written the way they should read. */
    #[Override]
    public static function getTitleCasePluralModelLabel(): string
    {
        return self::getPluralModelLabel();
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-mail-log::package.resource.plural');
    }

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return CapellCore::isPackageInstalled(MailLogServiceProvider::$packageName) && parent::shouldRegisterNavigation();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListMailLogEntries::route('/'),
            'view' => ViewMailLogEntry::route('/{record}'),
        ];
    }
}
