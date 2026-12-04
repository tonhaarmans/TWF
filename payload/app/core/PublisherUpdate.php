<?php
declare(strict_types=1);

require_once __DIR__ . '/UpdatePipeline.php';

/**
 * Transport-neutral entry point for a Publisher Brain update.
 *
 * Web UI, CLI launcher and future desktop launcher all call this class.
 * No HTTP assumptions belong here.
 */
final class PublisherUpdate
{
    public function __construct(
        private string $projectRoot,
        private array $site = []
    ) {}

    public function status(): array
    {
        return $this->pipeline()->status();
    }

    public function run(): array
    {
        return $this->pipeline()->run();
    }

    private function pipeline(): UpdatePipeline
    {
        return new UpdatePipeline($this->projectRoot, $this->site);
    }
}
