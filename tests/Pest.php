<?php

declare(strict_types=1);

use Capell\MailLog\Tests\MailLogTestCase;

pest()->extend(MailLogTestCase::class)->group('mail-log')->in('.');
