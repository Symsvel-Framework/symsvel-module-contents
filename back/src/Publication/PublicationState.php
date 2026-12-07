<?php

declare(strict_types=1);

namespace SymSvel\Module\Contents\Publication;

/** Pure revision pointers for one content/locale; persistence must enforce ownership and concurrency. */
final readonly class PublicationState
{
    public function __construct(
        public ?int $publishedRevision = null,
        public ?int $draftRevision = null,
    ) {
        if (($publishedRevision !== null && $publishedRevision < 1)
            || ($draftRevision !== null && $draftRevision < 1)
            || ($draftRevision !== null && $draftRevision === $publishedRevision)) {
            throw new \InvalidArgumentException('Invalid publication revision pointers.');
        }
    }

    public function withDraft(int $revision): self
    {
        return new self($this->publishedRevision, $revision);
    }

    public function publish(int $expectedDraft): self
    {
        if ($this->draftRevision === null || $expectedDraft !== $this->draftRevision) {
            throw new \DomainException('The expected draft revision is not current.');
        }

        return new self($this->draftRevision);
    }
}
