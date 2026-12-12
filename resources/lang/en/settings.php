<?php

declare(strict_types=1);

return [
    'advanced' => 'Advanced',
    'enabled' => 'Record outgoing email',
    'enabled_helper' => 'Keeps a row for every email the site sends, without the message itself or readable addresses. Switching this off stops new rows; existing rows stay until the clean-up removes them.',
    'retention_days' => 'Keep rows for',
    'retention_days_helper' => 'A daily clean-up deletes rows older than this. It relies on the Laravel scheduler running.',
];
