<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_value_php extends rex_yform_value_abstract
{
    public function enterObject()
    {
        $label = $this->getElement('label');
        $php = $this->getElement('php');

        // BC
        if ('' == $php) {
            $php = $label;
        }

        // No dynamic PHP code in live mode (same rule as REX_VALUE[output=php] in the core).
        if (rex::isLiveMode()) {
            $this->params['form_output'][$this->getId()] = rex::isBackend() ? rex_view::error(rex_i18n::msg('yform_php_live_mode')) : '';
            return;
        }

        ob_start();
        eval('?>' . $php);
        $out = ob_get_clean();
        $this->params['form_output'][$this->getId()] = $out;
    }

    public function getDescription(): string
    {
        return rex_escape('php|name|label|<?php echo date("mdY"); ?>');
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'value',
            'name' => 'php',
            'values' => [
                'name' => ['type' => 'name',    'label' => rex_i18n::msg('yform_values_defaults_name')],
                'label' => ['type' => 'text',    'label' => rex_i18n::msg('yform_values_defaults_label')],
                'php' => ['type' => 'textarea',    'attributes' => ['class' => 'form-control rex-code'], 'label' => rex_i18n::msg('yform_values_php_code')],
            ],
            'description' => rex_i18n::msg('yform_values_php_description'),
            'db_type' => ['none'],
            'is_hiddeninlist' => true,
            'famous' => false,
            'multi_edit' => 'always',
        ];
    }

    public static function getListValue($params)
    {
        $label = $params['params']['field']['label'];
        $php = $params['params']['field']['php'];
        $list = true;

        // BC
        if ('' == $php) {
            $php = $label;
        }

        if (rex::isLiveMode()) {
            return '';
        }

        ob_start();
        eval('?>' . $php);
        $out = ob_get_clean();

        return $out;
    }
}
