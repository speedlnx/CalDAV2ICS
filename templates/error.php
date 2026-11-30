<?php

use App\Support\View;

/** @var int $status */
/** @var string $message */
?>
<section class="card error-card">
    <h1>Errore <?= (int) $status ?></h1>
    <p><?= View::e($message) ?></p>
    <a href="/" class="btn btn-primary">Torna alla home</a>
</section>
