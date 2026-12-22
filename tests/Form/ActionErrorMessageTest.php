<?php

namespace Yakamara\YForm\Tests\Form;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Yakamara\YForm\Attribute\AsForm;
use Yakamara\YForm\Field\Text;
use Yakamara\YForm\Form\Action\Callback;
use Yakamara\YForm\Form\Action\Submission;
use Yakamara\YForm\Form\Definition\FormDefinition;
use Yakamara\YForm\Form\Form;

/**
 * @internal
 */
final class ActionErrorMessageTest extends TestCase
{
    public function testActionHasNoOwnMessageByDefault(): void
    {
        $definition = self::definition();
        $action = new Callback(static function (): void {});

        self::assertNull($action->failureMessage(new Submission($definition, $definition->build())));
    }

    public function testOwnMessageReplacesPlaceholders(): void
    {
        $definition = self::definition();
        $form = $definition->build()->setValues(['name' => 'Erika']);
        $action = new Callback(static function (): void {})->errorMessage('Mail an {name} nicht gesendet.');

        self::assertSame('Mail an Erika nicht gesendet.', $action->failureMessage(new Submission($definition, $form)));
    }

    public function testFailedActionShowsItsOwnMessageAndStopsTheChain(): void
    {
        $ran = [];
        $definition = self::definition([
            new Callback(static function () use (&$ran): void {
                $ran[] = 'first';
            })->errorMessage('Erste Aktion gescheitert.'),
            new Callback(static function () use (&$ran): void {
                $ran[] = 'second';
                throw new RuntimeException('smtp down');
            })->errorMessage('Mail an {name} nicht gesendet.'),
            new Callback(static function () use (&$ran): void {
                $ran[] = 'third';
            }),
        ]);

        $_POST = ['yform-t' => ['_yform' => '1', 'name' => 'Erika']];
        try {
            $html = $definition->run();
        } finally {
            $_POST = [];
        }

        self::assertSame(['first', 'second'], $ran);
        self::assertStringContainsString('Mail an Erika nicht gesendet.', $html);
        self::assertStringNotContainsString('Erste Aktion gescheitert.', $html);
        self::assertStringNotContainsString('smtp down', $html);
    }

    /** @param list<Callback> $actions */
    private static function definition(array $actions = []): FormDefinition
    {
        $definition = new class(new AsForm('t')) extends FormDefinition {
            /** @var list<Callback> */
            public array $testActions = [];

            public function fields(): iterable
            {
                yield Text::new('name');
            }

            public function actions(): iterable
            {
                return $this->testActions;
            }

            public function build(): Form
            {
                $form = parent::build();
                $form->csrf = false;
                return $form;
            }

            public function honeypot(): bool
            {
                return false;
            }

            protected function reportActionError(Throwable $exception): void {}
        };
        $definition->testActions = $actions;
        return $definition;
    }
}
