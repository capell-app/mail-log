<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\MailLog\Models\MailLogRecipient;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The recipient hashes that belong to a privacy subject: its verified address and the email
 * address held on its record, when either is present.
 *
 * @method static list<string> run(PrivacySubject $subject)
 */
final class ResolveMailLogSubjectHashesAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<string>
     */
    public function handle(PrivacySubject $subject): array
    {
        $addresses = [$subject->email];

        if ($subject->model instanceof Model) {
            $addresses[] = $subject->model->getAttribute('email');
        }

        $hashes = [];

        foreach ($addresses as $address) {
            $hash = MailLogRecipient::hashAddress($address);

            if ($hash !== null) {
                $hashes[$hash] = $hash;
            }
        }

        return array_values($hashes);
    }
}
