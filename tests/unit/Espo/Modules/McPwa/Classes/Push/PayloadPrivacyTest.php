<?php

namespace tests\unit\Espo\Modules\McPwa\Classes\Push;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\User;
use Espo\Modules\McPwa\Classes\Push\PayloadPrivacy;
use Espo\Modules\McPwa\Classes\Push\UserPreferences;
use PHPUnit\Framework\TestCase;

/**
 * The text of a notification stays off the device unless the user turned it on.
 */
class PayloadPrivacyTest extends TestCase
{
    private const PAYLOAD = [
        'title' => 'Assigned to you',
        'body' => 'Lead: Secret Client',
        'url' => '#Lead/view/1',
        'tag' => 'espo-notification-1',
    ];

    public function testTextIsReplacedOnTheServerByDefault(): void
    {
        $result = $this->createPrivacy(false)->apply(self::PAYLOAD, $this->createStub(User::class));

        $this->assertSame('MyChondo', $result['title']);
        $this->assertSame('New notification', $result['body']);
        $this->assertTrue($result['redacted']);
        $this->assertSame('#Lead/view/1', $result['url']);
        $this->assertStringNotContainsString('Secret', json_encode($result));
    }

    public function testTextIsKeptAndANeutralTextIsAddedWhenTheUserAsksForIt(): void
    {
        $result = $this->createPrivacy(true)->apply(self::PAYLOAD, $this->createStub(User::class));

        $this->assertSame('Assigned to you', $result['title']);
        $this->assertSame('Lead: Secret Client', $result['body']);
        $this->assertSame('MyChondo', $result['genericTitle']);
        $this->assertSame('New notification', $result['genericBody']);
        $this->assertArrayNotHasKey('redacted', $result);
    }

    private function createPrivacy(bool $showText): PayloadPrivacy
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $name) => $name === 'pwaAppName' ? 'MyChondo' : null
        );

        $language = $this->createStub(Language::class);
        $language->method('translate')->willReturn('New notification');

        $preferences = $this->createStub(UserPreferences::class);
        $preferences->method('showText')->willReturn($showText);

        return new PayloadPrivacy($config, $language, $preferences);
    }
}
