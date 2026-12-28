<?php

namespace Espo\Modules\McPwa\Classes\Push;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Text;

/**
 * Keeps the text of a notification off the device unless the user asked for it.
 *
 * Without the "show text" preference the title and body are replaced here, so the text never
 * leaves the server. With it, the payload also carries a neutral title and body: the service worker
 * shows them instead of the text when the session on the device has ended.
 */
class PayloadPrivacy
{
    public function __construct(
        private Config $config,
        private Language $language,
        private UserPreferences $userPreferences,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload, User $user): array
    {
        $title = (string) ($this->config->get('pwaAppName') ?: $this->config->get('applicationName') ?: 'CRM');
        $body = Text::translate($this->language, 'newNotification', 'mcPwaPush');

        if (!$this->userPreferences->showText($user)) {
            $payload['title'] = $title;
            $payload['body'] = $body;
            $payload['redacted'] = true;

            return $payload;
        }

        $payload['genericTitle'] = $title;
        $payload['genericBody'] = $body;

        return $payload;
    }
}
