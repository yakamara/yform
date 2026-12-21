<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_action_email extends rex_yform_action_abstract
{
    public function executeAction(): void
    {
        $mail_from = $this->getElement(2);
        $mail_to = $this->getElement(3);
        $mail_subject = $this->getElement(4);
        $mail_body = $this->getElement(5);

        foreach ($this->params['value_pool']['email'] as $search => $replace) {
            $mail_body = str_replace('###' . $search . '###', $replace, $mail_body);
            $mail_body = str_replace('+++' . $search . '+++', urlencode($replace), $mail_body);
            $mail_subject = str_replace('###' . $search . '###', $replace, $mail_subject);
            $mail_subject = str_replace('+++' . $search . '+++', urlencode($replace), $mail_subject);
            $mail_to = str_replace('###' . $search . '###', $replace, $mail_to);
            $mail_from = str_replace('###' . $search . '###', $replace, $mail_from);
        }

        $mail = new rex_mailer();
        $mail->AddAddress($mail_to, $mail_to);
        $mail->WordWrap = 80;
        $mail->FromName = $mail_from;
        $mail->From = $mail_from;
        $mail->Sender = $mail_from;
        $mail->Subject = $mail_subject;
        $mail->Body = nl2br($mail_body);
        $mail->AltBody = strip_tags($mail_body);
        if (isset($this->params['value_pool']['email_attachments']) && is_array($this->params['value_pool']['email_attachments'])) {
            foreach ($this->params['value_pool']['email_attachments'] as $v) {
                $mail->AddAttachment($v[1], $v[0]);
            }
        }
        // $mail->IsHTML(true);
        if (!$mail->Send() && '' != $this->getElement(6)) {
            $this->params['output'] .= $this->getElement(6);
        }
    }

    public function getDescription(): string
    {
        return 'action|email|from@email.de|to@email.de|Mailsubject|Mailbody###name###|[Fehlermeldung wenn Versand fehlgeschlagen ist/html]';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'action',
            'name' => 'email',
            'values' => [
                'from' => ['type' => 'text', 'label' => 'Absender'],
                'to' => ['type' => 'text', 'label' => 'Empfänger'],
                'subject' => ['type' => 'text', 'label' => 'Betreff'],
                'body' => ['type' => 'text', 'label' => 'Text'],
                'error_message' => ['type' => 'text', 'label' => 'Fehlermeldung, wenn der Versand fehlgeschlagen ist'],
            ],
        ];
    }
}
