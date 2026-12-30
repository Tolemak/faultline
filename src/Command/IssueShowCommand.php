<?php

declare(strict_types=1);

namespace App\Command;

use App\Query\IssueBriefFormatter;
use App\Query\IssueBriefQuery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'faultline:issues:show', description: 'Show a short brief of one issue with the stack trace of its newest event')]
final class IssueShowCommand extends Command
{
    private const int MAX_ID = 2147483647;
    private const int MAX_BYTES = 1000000;

    public function __construct(
        private readonly IssueBriefQuery $briefs,
        private readonly IssueBriefFormatter $formatter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Issue id, as printed by faultline:issues:list')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'text or json', 'text')
            ->addOption('max-bytes', null, InputOption::VALUE_REQUIRED, 'Maximum size of the output in bytes', '8000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = $input->getOption('format');
        if ('text' !== $format && 'json' !== $format) {
            $io->error('Format must be text or json.');

            return Command::FAILURE;
        }

        $maxBytes = filter_var($input->getOption('max-bytes'), \FILTER_VALIDATE_INT);
        if (false === $maxBytes || $maxBytes < IssueBriefFormatter::MIN_BYTES || $maxBytes > self::MAX_BYTES) {
            $io->error(\sprintf('Max bytes must be between %d and %d.', IssueBriefFormatter::MIN_BYTES, self::MAX_BYTES));

            return Command::FAILURE;
        }

        $id = filter_var($input->getArgument('id'), \FILTER_VALIDATE_INT);
        $brief = false === $id || $id < 1 || $id > self::MAX_ID ? null : $this->briefs->find($id);
        if (null === $brief) {
            $io->error('Unknown issue.');

            return Command::FAILURE;
        }

        $output->write($this->formatter->format($brief, 'json' === $format, $maxBytes), false, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
