export const accountPage = `<section class="shell account-shell">
  <p id="account-status" role="status" aria-live="polite" class="account-status">Accountverbinding controleren…</p>
  <noscript><p>Schakel JavaScript in om je account te gebruiken.</p></noscript>
  <div id="account-guest" hidden>
    <div class="auth-layout">
      <article class="auth-card">
        <nav class="auth-tabs" aria-label="Accountacties">
          <button type="button" data-auth-view="login" aria-pressed="true">Inloggen</button>
          <button type="button" data-auth-view="register" aria-pressed="false">Registreren</button>
        </nav>
        <form method="post" action="/account/" id="login-form" data-auth-form="login">
          <h2>Welkom terug</h2>
          <label for="login-email">E-mailadres</label><input id="login-email" name="email" type="email" maxlength="255" autocomplete="username" required>
          <label for="login-password">Wachtwoord</label><input id="login-password" name="password" type="password" autocomplete="current-password" required>
          <button type="submit" class="button primary">Inloggen</button>
          <button type="button" class="auth-link" data-auth-view="forgot">Wachtwoord vergeten?</button>
          <button type="button" class="auth-link" data-auth-view="resend">Verificatiemail opnieuw sturen</button>
        </form>
        <form method="post" action="/account/" id="register-form" data-auth-form="register" hidden>
          <h2>Maak een account</h2>
          <label for="register-name">Naam</label><input id="register-name" name="display_name" maxlength="150" autocomplete="name" required>
          <label for="register-email">E-mailadres</label><input id="register-email" name="email" type="email" maxlength="255" autocomplete="email" required>
          <label for="register-password">Wachtwoord</label><input id="register-password" name="password" type="password" minlength="12" autocomplete="new-password" required>
          <p class="auth-hint">Minimaal 12 tekens en maximaal 72 UTF-8 bytes.</p>
          <label for="register-confirm">Herhaal wachtwoord</label><input id="register-confirm" name="confirm" type="password" minlength="12" autocomplete="new-password" required>
          <button type="submit" class="button primary">Account aanmaken</button>
        </form>
        <form method="post" action="/account/" id="forgot-form" data-auth-form="forgot" hidden>
          <h2>Wachtwoord herstellen</h2>
          <p>Vraag een link aan om een nieuw wachtwoord in te stellen.</p>
          <label for="forgot-email">E-mailadres</label><input id="forgot-email" name="email" type="email" maxlength="255" autocomplete="email" required>
          <button type="submit" class="button primary">Verstuur herstellink</button>
          <button type="button" class="auth-link" data-auth-view="login">Terug naar inloggen</button>
        </form>
        <form method="post" action="/account/" id="resend-form" data-auth-form="resend" hidden>
          <h2>Verificatiemail aanvragen</h2>
          <label for="resend-email">E-mailadres</label><input id="resend-email" name="email" type="email" maxlength="255" autocomplete="email" required>
          <button type="submit" class="button primary">Verstuur verificatiemail</button>
          <button type="button" class="auth-link" data-auth-view="login">Terug naar inloggen</button>
        </form>
        <div class="auth-google" id="google-option">
          <span>of</span><button type="button" class="button secondary" id="google-login">Inloggen met Google</button>
        </div>
      </article>
      <aside class="auth-info"><h2>Je eigen 3D-data in gebruik</h2><p>Met een account kun je straks toegang tot de landelijke datasets beheren. De kennisbank is ook zonder account beschikbaar.</p><a class="button secondary" href="/kennisbank/">Naar de kennisbank</a></aside>
    </div>
  </div>
  <div id="account-user" hidden>
    <article class="auth-card account-identity">
      <div><h2 id="account-name"></h2><p id="account-email"></p></div>
      <button type="button" class="button secondary" id="logout">Uitloggen</button>
    </article>
    <article class="auth-card billing-card">
      <div class="billing-heading"><div><h2>Mijn abonnement</h2><p id="billing-status" role="status" aria-live="polite">Abonnement ophalen…</p></div><strong class="billing-plan" id="billing-plan"></strong></div>
      <dl class="billing-details" id="billing-details" hidden><div><dt>Maandprijs DATA</dt><dd id="billing-price"></dd></div><div><dt>Geldig tot (UTC)</dt><dd id="billing-period"></dd></div><div><dt>API-toegang</dt><dd id="billing-access"></dd></div></dl>
      <p class="billing-notice" id="billing-notice" role="status" aria-live="polite" hidden></p>
      <div class="actions billing-actions">
        <button type="button" class="button primary" id="billing-checkout" hidden>DATA afsluiten</button>
        <button type="button" class="button secondary" id="billing-portal" hidden>Abonnement beheren</button>
        <button type="button" class="button secondary" id="billing-refresh" hidden>Status verversen</button>
        <a class="button primary" id="billing-stripe-link" target="_blank" rel="noopener noreferrer" hidden>Open Stripe (test)</a>
        <button type="button" class="auth-link" id="billing-new-request" hidden>Nieuwe betaalaanvraag</button>
      </div>
      <p class="auth-hint" id="billing-test-note" hidden>Testomgeving: gebruik uitsluitend Stripe-testgegevens. Stripe opent direct in een nieuw tabblad. Keer daarna terug; Billing bevestigt je toegangsrechten.</p>
    </article>
    <article class="auth-card key-card" id="key-card" hidden>
      <div class="billing-heading"><div><h2>Mijn API-keys</h2><p id="billing-keys-summary">Abonnement ophalen…</p></div></div>
      <div id="key-panel" hidden>
        <div class="key-toolbar"><strong id="key-quota"></strong><button type="button" class="button secondary" id="key-reload">API-keys verversen</button></div>
        <p id="key-notice" class="billing-notice" role="status" aria-live="polite" hidden></p>
        <div id="key-secret" class="key-secret" hidden></div>
        <div id="key-create"></div>
        <div id="key-list" aria-label="API-keys"></div>
        <div id="key-detail" hidden></div>
        <p class="auth-hint">Wijzigingen worden eerst opgeslagen en vervolgens naar de KV-namespace van je omgeving gesynchroniseerd. De status bevestigt geen onmiddellijke beschikbaarheid op alle edge-locaties.</p>
      </div>
    </article>
  </div>
  <button type="button" class="button secondary" id="account-retry" hidden>Opnieuw proberen</button>
</section>`;
