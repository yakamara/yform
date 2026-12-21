<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_action_showtext extends rex_yform_action_abstract
{
    public function executeAction(): void
    {
        $text = $this->getElement(2);

        $text = rex_i18n::translate($text, false);

        if ('0' == $this->getElement(5)) {
            $text = nl2br(rex_escape($text));
        }

        $text = $this->getElement(3) . $text . $this->getElement(4);

        foreach ($this->params['value_pool']['email'] as $search => $replace) {
            if (is_scalar($search) && is_scalar($replace)) {
                $text = str_replace('###' . $search . '###', $replace, $text);
            }
        }

        $this->params['output'] .= $text;
    }

    public function getDescription(): string
    {
        return 'action|showtext|Antworttext|&lt;p&gt;|&lt;/p&gt;|[0 for specialchars + nl2br]';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'action',
            'name' => 'showtext',
            'values' => [
                'text' => ['type' => 'text', 'label' => 'Antworttext'],
                'prepend' => ['type' => 'text', 'label' => 'HTML vor dem Text'],
                'append' => ['type' => 'text', 'label' => 'HTML nach dem Text'],
                'format' => ['type' => 'text', 'label' => '0 = Text, sonst HTML'],
            ],
        ];
    }
}
