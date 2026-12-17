<?php
// Shared suggestions only; each form still validates its submitted timezone server-side.
$timezoneSuggestions = is_array($timezones ?? null) ? $timezones : DateTimeZone::listIdentifiers();
?>
<datalist id="timezone-suggestions"><?php foreach ($timezoneSuggestions as $timezoneSuggestion): ?><option value="<?= e((string) $timezoneSuggestion) ?>"></option><?php endforeach; ?></datalist>
