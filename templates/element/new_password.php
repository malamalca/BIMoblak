<?php
use App\Lib\PasswordPolicy;

echo $this->Form->control('password', [
    'type' => 'password',
    'label' => $creating ? 'Začetno geslo' : 'Novo geslo',
    'autocomplete' => 'new-password',
    'minlength' => PasswordPolicy::MIN_LENGTH,
    'pattern' => PasswordPolicy::PATTERN,
    'title' => PasswordPolicy::MESSAGE,
    'value' => '',
    'required' => $required,
]);
?>
<p><?= h(PasswordPolicy::MESSAGE) ?>
<?php if (!$required) :
    ?>Pustite prazno, če gesla ne želite spremeniti.<?php
endif; ?>
<?php if ($creating) :
    ?>Geslo uporabniku posredujte po varni poti.<?php
endif; ?>
</p>
