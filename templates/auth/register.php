<?php

use App\Support\View;

/** @var string $csrfToken */
/** @var string|null $error */
/** @var string|null $oldEmail */
?>
<section class="auth-card">
    <h1>Crea un account</h1>
    <p class="subtitle">Ogni account ha le proprie connessioni CalDAV cifrate e isolate.</p>

    <?php if (!empty($error)): ?>
        <div class="alert alert-error" role="alert"><?= View::e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="/register" class="stack-form">
        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">

        <label class="field">
            <span>Email</span>
            <input type="email" name="email" required autocomplete="email" value="<?= View::e($oldEmail ?? '') ?>">
        </label>

        <label class="field">
            <span>Password (minimo 10 caratteri)</span>
            <input type="password" name="password" required minlength="10" autocomplete="new-password">
        </label>

        <label class="field">
            <span>Conferma password</span>
            <input type="password" name="password_confirm" required minlength="10" autocomplete="new-password">
        </label>

        <button type="submit" class="btn btn-primary">Registrati</button>
    </form>

    <p class="auth-switch">Hai già un account? <a href="/login">Accedi</a></p>
</section>
