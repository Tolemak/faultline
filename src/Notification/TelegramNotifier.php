<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Issue;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class TelegramNotifier
{
    private const string ENDPOINT = 'https://api.telegram.org/bot%s/sendMessage';
    private const int LISTED = 15;
    private const int SUMMARY_TITLE_WIDTH = 80;

    public function __construct(
        private HttpClientInterface $httpClient,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
        #[Autowire(env: 'TELEGRAM_BOT_TOKEN')]
        private string $token,
        #[Autowire(env: 'TELEGRAM_CHAT_ID')]
        private string $chatId,
    ) {
    }

    public function isEnabled(): bool
    {
        return 1 === preg_match('/^\d+:[A-Za-z0-9_-]+$/', $this->token) && 1 === preg_match('/^-?\d+$|^@\w+$/', $this->chatId);
    }

    /**
     * @param non-empty-list<Issue> $issues
     */
    public function send(array $issues, bool $possibleRepeat = false): SendResult
    {
        if (!$this->isEnabled()) {
            return new SendResult(SendStatus::Failed);
        }

        $text = 1 === \count($issues) ? $this->message($issues[0]) : $this->summary($issues);
        $response = null;

        try {
            $response = $this->httpClient->request('POST', \sprintf(self::ENDPOINT, $this->token), [
                'json' => [
                    'chat_id' => $this->chatId,
                    'text' => $possibleRepeat ? "<i>Possible repeat</i>\n".$text : $text,
                    'parse_mode' => 'HTML',
                    'link_preview_options' => ['is_disabled' => true],
                ],
                'timeout' => 5,
                'max_duration' => 10,
            ]);
            $status = $response->getStatusCode();

            if (200 === $status) {
                return new SendResult(SendStatus::Sent);
            }

            $this->logger->warning('Telegram notification failed: {reason}', ['reason' => 'HTTP '.$status]);

            return new SendResult(SendStatus::Failed, 429 === $status ? self::retryAfter($response) : null);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Telegram notification failed: {reason}', ['reason' => $this->redact($e->getMessage())]);

            return new SendResult($response?->getInfo('pretransfer_time') > 0 ? SendStatus::Unknown : SendStatus::Failed);
        }
    }

    private static function retryAfter(ResponseInterface $response): ?int
    {
        try {
            $seconds = $response->toArray(false)['parameters']['retry_after'] ?? null;
        } catch (ExceptionInterface) {
            return null;
        }

        return \is_int($seconds) && $seconds > 0 ? $seconds : null;
    }

    private function redact(string $text): string
    {
        return str_replace($this->token, '[token]', $text);
    }

    private function message(Issue $issue): string
    {
        $lines = [
            $this->heading($issue),
            self::escape($issue->getTitle()),
        ];
        if (null !== $issue->getCulprit()) {
            $lines[] = '<code>'.self::escape($issue->getCulprit()).'</code>';
        }
        $lines[] = self::escape($this->url($issue));

        return implode("\n", $lines);
    }

    /**
     * Only the first issues are listed, to stay within the length limit of a Telegram message.
     *
     * @param list<Issue> $issues
     */
    private function summary(array $issues): string
    {
        $lines = [\sprintf('<b>%d alerts</b>', \count($issues))];
        foreach (\array_slice($issues, 0, self::LISTED) as $issue) {
            $lines[] = $this->heading($issue).' · '.self::escape(mb_strimwidth($issue->getTitle(), 0, self::SUMMARY_TITLE_WIDTH, '...'));
            $lines[] = self::escape($this->url($issue));
        }
        if (\count($issues) > self::LISTED) {
            $lines[] = \sprintf('…and %d more', \count($issues) - self::LISTED);
        }

        return implode("\n", $lines);
    }

    private function heading(Issue $issue): string
    {
        return \sprintf('<b>%s</b> · %s · M%d', null === $issue->getRegressedAt() ? 'New issue' : 'Regression', self::escape($issue->getProject()->getName()), $issue->getLevel()->magnitude());
    }

    private function url(Issue $issue): string
    {
        return $this->urls->generate('app_issue', [
            'slug' => $issue->getProject()->getSlug(),
            'id' => $issue->getId(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
