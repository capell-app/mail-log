<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Privacy;

use Capell\Core\Contracts\Privacy\PrivacySubjectEraser;
use Capell\Core\Contracts\Privacy\PrivacySubjectExporter;
use Capell\Core\Data\Privacy\PrivacyErasureReceiptData;
use Capell\Core\Data\Privacy\PrivacyExportSectionData;
use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\Core\Enums\PrivacyErasureMode;
use Capell\MailLog\Actions\BuildMailLogPrivacyExportAction;
use Capell\MailLog\Actions\EraseMailLogPrivacyDataAction;
use Capell\MailLog\Actions\ResolveMailLogSubjectHashesAction;
use Override;

/**
 * Exports and deletes the mail a person was sent through Core's privacy registry. A subject is
 * matched by the keyed hash of its address, which is all the log holds.
 */
final class MailLogPrivacyContributor implements PrivacySubjectEraser, PrivacySubjectExporter
{
    public const string KEY = 'mail-log';

    #[Override]
    public function contributor(): string
    {
        return self::KEY;
    }

    #[Override]
    public function supports(PrivacySubject $subject): bool
    {
        return ResolveMailLogSubjectHashesAction::run($subject) !== [];
    }

    #[Override]
    public function export(PrivacySubject $subject): PrivacyExportSectionData
    {
        return new PrivacyExportSectionData(BuildMailLogPrivacyExportAction::run($subject));
    }

    #[Override]
    public function erase(PrivacySubject $subject, PrivacyErasureMode $mode): PrivacyErasureReceiptData
    {
        // Rows are deleted whichever mode is asked for: nothing has to be kept.
        return new PrivacyErasureReceiptData(self::KEY, PrivacyErasureMode::Delete, EraseMailLogPrivacyDataAction::run($subject));
    }

    #[Override]
    public function retainsSuppressionMarker(): bool
    {
        return false;
    }
}
