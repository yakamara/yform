<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_action_copy_value extends rex_yform_action_abstract
{
    public function executeAction(): void
    {
        $label_from = $this->getElement(2);
        $label_to = $this->getElement(3);

        foreach ($this->params['value_pool']['sql'] as $key => $value) {
            if ($label_from == $key) {
                $this->params['value_pool']['sql'][$label_to] = $value;
                break;
            }
        }
    }

    public function getDescription(): string
    {
        return 'action|copy_value|label_from|label_to';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'action',
            'name' => 'copy_value',
            'values' => [
                'from' => ['type' => 'text', 'label' => 'Feldname der Quelle'],
                'to' => ['type' => 'text', 'label' => 'Feldname des Ziels'],
            ],
        ];
    }
}
