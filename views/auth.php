<div class="auth-card">
  <a class="brand auth-brand" href="/"><?= brand_mark() ?><span>ear<span class="brand-light">log</span></span></a>
  <p class="eyebrow">YOUR MUSIC, YOUR HISTORY</p>
  <h1><?= $mode === 'register' ? 'Create your account' : 'Welcome back' ?></h1>
  <p class="muted"><?= $mode === 'register' ? 'Start keeping track of everything you listen to.' : 'Sign in to your listening dashboard.' ?></p>
  <form method="post" action="<?= e($mode === 'register' ? '/register' : login_path()) ?>">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <?php if ($mode === 'register'): ?>
      <label>Username<input name="username" autocomplete="username" minlength="2" maxlength="32" pattern="<?= e(USERNAME_PATTERN) ?>" title="<?= e(USERNAME_RULE) ?>" spellcheck="false" autocapitalize="off" required></label>
      <p class="muted small-text field-hint"><?= e(USERNAME_RULE) ?> It is part of your profile address (/u/name).</p>
      <label>Email<input type="email" name="email" autocomplete="email" required></label>
    <?php else: ?>
      <label>Username or email<input name="login" autocomplete="username" required></label>
    <?php endif; ?>
    <label>Password<input type="password" name="password" autocomplete="<?= $mode === 'register' ? 'new-password' : 'current-password' ?>" minlength="<?= $mode === 'register' ? PASSWORD_MIN : 1 ?>"<?= $mode === 'register' ? ' maxlength="' . PASSWORD_MAX . '"' : '' ?> required></label>
    <button class="button primary full" type="submit"><?= $mode === 'register' ? 'Create account' : 'Sign in' ?></button>
  </form>
  <?php if (($mode === 'register' && !login_hidden()) || ($mode !== 'register' && !empty($registration))): ?>
  <p class="auth-switch"><?= $mode === 'register' ? 'Already have an account?' : 'New here?' ?> <a href="<?= $mode === 'register' ? '/login' : '/register' ?>"><?= $mode === 'register' ? 'Sign in' : 'Create an account' ?></a></p>
  <?php endif; ?>
</div>
