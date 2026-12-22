<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;

final class ApiDocumentationTest extends TestCase
{
    public function testEveryRegisteredActionIsNamedInTheApiDoc(): void
    {
        $api = new \ReflectionClass(\RunnerDeck\Http\Api::class);
        $names = ['csrf_token', 'login', 'passkey_login_options', 'passkey_login'];
        foreach (['GET_ACTIONS', 'POST_ACTIONS'] as $constant) {
            $value = $api->getReflectionConstant($constant);
            $this->assertInstanceOf(\ReflectionClassConstant::class, $value);
            /** @var array<string, class-string> $map */
            $map = $value->getValue();
            foreach (array_keys($map) as $name) {
                $names[] = $name;
            }
        }

        $doc = (string) file_get_contents(dirname(__DIR__, 4) . '/API.md');
        $missing = [];
        foreach ($names as $name) {
            $named = str_contains($doc, 'action=' . $name) || str_contains($doc, '`' . $name . '`');
            if (!$named) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'API.md is missing: ' . implode(', ', $missing));
    }
}
