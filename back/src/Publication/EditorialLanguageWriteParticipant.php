<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Languages\Service\LanguageWriteParticipant;

/** @internal Runtime language writes share the editorial publication boundary. */
final readonly class EditorialLanguageWriteParticipant implements LanguageWriteParticipant
{
    /** @param \Closure():EditorialImagePublication $publication */
    public function __construct(private Connection $connection,private \Closure $publication) {}

    public function write(Connection $connection,callable $write): array
    {
        if ($connection!==$this->connection) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        return ($this->publication)()->mutateAndSynchronizeAll($write);
    }
}
