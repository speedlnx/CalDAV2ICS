<?php

use App\Support\View;

/** @var string $csrfToken */
/** @var bool $allowRegistration */
/** @var string|null $error */
/** @var string|null $oldEmail */
?>
<section class="auth-card">
    <h1>Accedi</h1>
    <p class="subtitle">Gestisci i tuoi calendari CalDAV e i relativi feed ICS in sola lettura.</p>

    <?php if (!empty($error)): ?>
        <div class="alert alert-error" role="alert"><?= View::e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="/login" class="stack-form">
        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">

        <label class="field">
            <span>Email</span>
            <input type="email" name="email" required autocomplete="email" value="<?= View::e($oldEmail ?? '') ?>">
        </label>

        <label class="field">
            <span>Password</span>
            <input type="password" name="password" required autocomplete="current-password">
        </label>

        <button type="submit" class="btn btn-primary">Accedi</button>
    </form>

    <?php if (!empty($allowRegistration)): ?>
        <p class="auth-switch">Non hai un account? <a href="/register">Registrati</a></p>
    <?php endif; ?>
</section>
