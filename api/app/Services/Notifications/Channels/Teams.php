<?php

namespace App\Services\Notifications\Channels;

/**
 * Microsoft Teams: a Workflows webhook, from the template "Send webhook alerts to a channel"
 * (the trigger "When a Teams webhook request is received"). Microsoft retired the Office 365
 * connectors (*.webhook.office.com), so the panel refuses them. The body is a message with one
 * Adaptive Card 1.4:
 *
 *     {"type": "message", "attachments": [{"contentType": "application/vnd.microsoft.card.adaptive",
 *       "content": {"type": "AdaptiveCard", "version": "1.4", "body": [TextBlock, ...]}}]}
 *
 * The title is a bold TextBlock. Each line of the text is a TextBlock with "wrap", because
 * Teams does not always show a line break in a TextBlock.
 *
 * A TextBlock shows Markdown, also a link with a different text ("[text](address)"). A
 * customer sets some values, for example the keyword of an uptime check, and an administrator
 * can get the message. Thus the text puts a zero-width space between "]" and "(": the text
 * looks the same, but it is not a link. An address alone stays a link with the address as the
 * text.
 */
class Teams extends UrlChannel
{
    /** The hosts of the Workflows webhooks. */
    private const HOSTS = ['.logic.azure.com', '.api.powerplatform.com'];

    /** The hosts of the retired connectors. */
    private const RETIRED = ['.webhook.office.com', 'outlook.office.com', 'outlook.office365.com'];

    protected function refusal(array $url): ?string
    {
        if (self::hostIn($url['host'], self::RETIRED)) {
            return Texts::TEAMS_RETIRED;
        }

        return self::hostIn($url['host'], self::HOSTS) && in_array($url['port'], [null, 443], true)
            ? null
            : Texts::wrongHost('teams', 'https://…logic.azure.com/ or https://…api.powerplatform.com/');
    }

    /** The end of the ID of the workflow. */
    protected function hint(array $url): string
    {
        return preg_match('#/workflows/([^/]{8,})#', $url['path'], $m) ? substr($m[1], -4) : '';
    }

    public function request(array $config, Message $message): ChannelRequest
    {
        $body = [['type' => 'TextBlock', 'text' => self::noLink(Message::cut($message->title, 300)), 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true]];
        $lines = 0;
        foreach ($message->paragraphs() as $paragraph) {
            foreach (explode("\n", $paragraph) as $i => $line) {
                if (++$lines > 80) {
                    break 2;
                }
                $body[] = ['type' => 'TextBlock', 'text' => self::noLink(Message::cut($line, 1000)), 'wrap' => true, 'spacing' => $i === 0 ? 'Medium' : 'None'];
            }
        }

        return new ChannelRequest($config['url'], [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $body,
                ],
            ]],
        ]);
    }

    /** A text in which "[text](address)" is not a link. */
    public static function noLink(string $text): string
    {
        return str_replace('](', "]\u{200B}(", $text);
    }
}
