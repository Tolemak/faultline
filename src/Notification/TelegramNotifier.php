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
    private const int MAX_LENGTH = 4096;
    private const string REPEAT_MARK = "<i>Possible repeat</i>\n";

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
     * A message that Telegram refuses is replaced by a short notice without any text of the issues, so that it does not hold back the alerts for ever.
     *
     * @param non-empty-list<Issue> $issues
     */
    public function send(array $issues, bool $possibleRepeat = false): SendResult
    {
        if (!$this->isEnabled()) {
            return new SendResult(SendStatus::Failed);
        }

        $text = 1 === \count($issues) ? $this->message($issues[0]) : $this->summary($issues);
        $result = $this->post(($possibleRepeat ? self::REPEAT_MARK : '').$text, 'HTML');
        if (!$result->refused) {
            return $result;
        }

        $notice = \sprintf("Telegram refused the text of %d alert(s). See Faultline:\n%s", \count($issues), $this->urls->generate('app_projects', [], UrlGeneratorInterface::ABSOLUTE_URL));

        return $this->post(($possibleRepeat ? "Possible repeat\n" : '').$notice, null);
    }

    private function post(string $text, ?string $parseMode): SendResult
    {
        $response = null;

        try {
            $response = $this->httpClient->request('POST', \sprintf(self::ENDPOINT, $this->token), [
                'json' => [
                    'chat_id' => $this->chatId,
                    'text' => $text,
                    'link_preview_options' => ['is_disabled' => true],
                ] + (null === $parseMode ? [] : ['parse_mode' => $parseMode]),
                'timeout' => 5,
                'max_duration' => 10,
            ]);
            $status = $response->getStatusCode();

            if (200 === $status) {
                return new SendResult(SendStatus::Sent);
            }

            $this->logger->warning('Telegram notification failed: {reason}', ['reason' => 'HTTP '.$status]);

            return new SendResult(SendStatus::Failed, 429 === $status ? self::retryAfter($response) : null, 400 === $status);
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
     * Lists as many of the first issues as fit in a Telegram message, together with the mark of a repeat and the count of the rest.
     *
     * @param list<Issue> $issues
     */
    private function summary(array $issues): string
    {
        $lines = [\sprintf('<b>%d alerts</b>', \count($issues))];
        $length = self::length(self::REPEAT_MARK.$lines[0].self::rest(\count($issues)));
        $listed = 0;
        foreach (\array_slice($issues, 0, self::LISTED) as $issue) {
            $entry = $this->heading($issue).' · '.self::escape(mb_strimwidth($issue->getTitle(), 0, self::SUMMARY_TITLE_WIDTH, '...'))."\n".self::escape($this->url($issue));
            $length += self::length("\n".$entry);
            if ($length > self::MAX_LENGTH) {
                break;
            }
            $lines[] = $entry;
            ++$listed;
        }

        $rest = \count($issues) - $listed;

        return implode("\n", $lines).($rest > 0 ? self::rest($rest) : '');
    }

    private static function rest(int $count): string
    {
        return \sprintf("\n…and %d more", $count);
    }

    /**
     * The length as Telegram counts it: after parsing the HTML, in UTF-16 code units to be on the safe side.
     */
    private static function length(string $html): int
    {
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return intdiv(\strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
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
