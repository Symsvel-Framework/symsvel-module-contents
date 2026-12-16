<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingWriteParticipant;

/**
 * @internal Runtime settings affecting public eligibility. No dependency
 * from Settings back to Contents. Lazy service resolution avoids cycles.
 */
final readonly class EditorialSettingWriteParticipant implements SettingWriteParticipant
{
    private const PRIMARY='languages.primary_language';
    private const MULTILINGUAL='languages.multilingual';

    /** @param \Closure():EditorialImagePublication $publication
     * @param \Closure():SettingManager $settings
     */
    public function __construct(
        private Connection $connection,
        private \Closure $publication,
        private \Closure $settings,
    ) {}

    public function supports(array $keys): bool
    {
        return in_array(self::MULTILINGUAL,$keys,true) || in_array(self::PRIMARY,$keys,true);
    }

    public function write(Connection $connection,array $keys,callable $write): void
    {
        if ($connection!==$this->connection || !$this->supports($keys)) {
            throw new \LogicException('contents.documents.active_transaction');
        }
        if (in_array(self::PRIMARY,$keys,true)) {
            // Initial setup owns an existing transaction. No public media
            // may have been published before site language initialization.
            // Never authorize runtime reassignment or nested eligibility edits.
            $current=($this->settings)()->currentValues([self::PRIMARY])[self::PRIMARY];
            if (!$connection->isAutoCommit() || !$connection->isTransactionActive()
                || $current!==null || array_diff($keys,[self::PRIMARY,self::MULTILINGUAL])!==[]
                || (int)$connection->fetchOne(
                    'SELECT COUNT(*) FROM symsvel_content_locales WHERE published_revision IS NOT NULL',
                )!==0
                || (int)$connection->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections')!==0) {
                throw new \DomainException('contents.documents.recovery_conflict');
            }
            $write();
            return;
        }
        ($this->publication)()->mutateAndSynchronizeAll($write);
    }
}
