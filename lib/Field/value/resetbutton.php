<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_value_resetbutton extends rex_yform_value_abstract
{
    public function enterObject()
    {
        $this->setValue($this->getElement(3));

        if ($this->needsOutput()) {
            $this->params['form_output'][$this->getId()] = $this->parse('value.resetbutton.tpl.php');
        }
    }

    public function getDescription(): string
    {
        return 'resetbutton|name|label|value|cssclassname';
    }

    /**
     * A reset button discards all input with one click and is rarely wanted (#1381).
     */
    public function isDeprecated(): bool
    {
        return true;
    }
}
