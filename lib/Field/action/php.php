<?php

class rex_yform_action_php extends rex_yform_action_abstract
{
    public function executeAction(): void
    {
        $php = $this->getElement(2);

        if ('' == $php) {
            return;
        }

        // No dynamic PHP code in live mode (same rule as REX_VALUE[output=php] in the core).
        if (rex::isLiveMode()) {
            return;
        }

        eval('?>' . $php . '<?php ');
    }

    public function getDescription(): string
    {
        return 'action|php|&lt;?php echo date("mdY"); ?&gt;';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'action',
            'name' => 'php',
            'values' => [
                'php' => ['type' => 'text', 'label' => 'PHP-Code'],
            ],
        ];
    }
}
