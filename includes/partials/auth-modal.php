<?php
/**
 * Unified Auth Modal (Sign In, Register, Request Password Reset, Confirm Password Reset).
 */
?>
<div
  class="modal-backdrop"
  id="auth-modal"
  role="dialog"
  aria-modal="true"
  aria-labelledby="auth-modal-title"
  hidden
>
  <div class="modal-dialog" role="document">
    <div class="modal-header">
      <div>
        <p class="modal-eyebrow">Visitor Slideshow Account</p>
        <h2 class="modal-title" id="auth-modal-title">Sign In to Continue</h2>
      </div>
      <button type="button" class="modal-close" id="auth-modal-close" aria-label="Close authentication modal">
        <span aria-hidden="true">&times;</span>
      </button>
    </div>

    <div class="auth-tabs" role="tablist" aria-label="Authentication options">
      <button type="button" class="auth-tab is-active" role="tab" aria-selected="true" data-auth-tab="login">
        Sign In
      </button>
      <button type="button" class="auth-tab" role="tab" aria-selected="false" data-auth-tab="register">
        Register
      </button>
      <button type="button" class="auth-tab" role="tab" aria-selected="false" data-auth-tab="reset">
        Reset Password
      </button>
    </div>

    <div class="modal-body">
      <div class="form-alert" id="auth-global-alert" role="alert" hidden></div>

      <!-- SIGN IN PANEL -->
      <form class="auth-panel" id="form-login" data-auth-panel="login" novalidate>
        <div class="form-group">
          <label for="login-identifier" class="form-label">Username or Email</label>
          <input
            type="text"
            id="login-identifier"
            name="identifier"
            class="form-input"
            autocomplete="username"
            placeholder="e.g. alex_studio or alex@example.com"
            required
          >
          <p class="field-error" data-error-for="identifier"></p>
        </div>

        <div class="form-group">
          <div class="form-label-row">
            <label for="login-password" class="form-label">Password</label>
            <button type="button" class="link-btn" data-auth-switch="reset">Forgot password?</button>
          </div>
          <div class="input-password-wrap">
            <input
              type="password"
              id="login-password"
              name="password"
              class="form-input"
              autocomplete="current-password"
              placeholder="Enter your password"
              required
            >
            <button type="button" class="toggle-password" data-toggle-password="login-password" aria-label="Show password">
              Show
            </button>
          </div>
          <p class="field-error" data-error-for="password"></p>
        </div>

        <button type="submit" class="btn btn-primary btn-block">
          <span class="btn-label">Sign In</span>
        </button>
        <p class="auth-footnote">
          Inactive accounts are blocked from signing in. Need access? Contact the event admin.
        </p>
      </form>

      <!-- REGISTER PANEL -->
      <form class="auth-panel" id="form-register" data-auth-panel="register" hidden novalidate>
        <div class="form-group">
          <label for="reg-username" class="form-label">Username</label>
          <input
            type="text"
            id="reg-username"
            name="username"
            class="form-input"
            autocomplete="username"
            placeholder="3-32 chars (letters, numbers, _ . -)"
            required
          >
          <p class="field-error" data-error-for="username"></p>
        </div>

        <div class="form-group">
          <label for="reg-email" class="form-label">Email Address</label>
          <input
            type="email"
            id="reg-email"
            name="email"
            class="form-input"
            autocomplete="email"
            placeholder="you@example.com"
            required
          >
          <p class="field-error" data-error-for="email"></p>
        </div>

        <div class="form-row-2">
          <div class="form-group">
            <label for="reg-password" class="form-label">Password</label>
            <div class="input-password-wrap">
              <input
                type="password"
                id="reg-password"
                name="password"
                class="form-input"
                autocomplete="new-password"
                placeholder="Min 8 characters"
                required
              >
              <button type="button" class="toggle-password" data-toggle-password="reg-password" aria-label="Show password">
                Show
              </button>
            </div>
            <p class="field-error" data-error-for="password"></p>
          </div>

          <div class="form-group">
            <label for="reg-password-confirm" class="form-label">Confirm Password</label>
            <div class="input-password-wrap">
              <input
                type="password"
                id="reg-password-confirm"
                name="password_confirm"
                class="form-input"
                autocomplete="new-password"
                placeholder="Repeat password"
                required
              >
              <button type="button" class="toggle-password" data-toggle-password="reg-password-confirm" aria-label="Show password">
                Show
              </button>
            </div>
            <p class="field-error" data-error-for="password_confirm"></p>
          </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">
          <span class="btn-label">Create Account</span>
        </button>
      </form>

      <!-- REQUEST RESET PANEL -->
      <form class="auth-panel" id="form-request-reset" data-auth-panel="reset" hidden novalidate>
        <p class="panel-intro">
          Enter the email linked to your active account. We will issue a single-use reset token valid for 30 minutes.
        </p>

        <div class="form-group">
          <label for="reset-email" class="form-label">Account Email</label>
          <input
            type="email"
            id="reset-email"
            name="email"
            class="form-input"
            autocomplete="email"
            placeholder="you@example.com"
            required
          >
          <p class="field-error" data-error-for="email"></p>
        </div>

        <button type="submit" class="btn btn-primary btn-block">
          <span class="btn-label">Send Reset Link</span>
        </button>

        <div class="dev-reset-box" id="dev-reset-box" hidden>
          <p class="dev-reset-title">Local XAMPP Dev Preview</p>
          <p class="dev-reset-desc">No SMTP server is required locally. Use your generated reset link directly:</p>
          <div class="dev-reset-actions">
            <button type="button" class="btn btn-secondary btn-sm" id="btn-use-dev-reset">
              Open Reset Form Now
            </button>
          </div>
        </div>

        <p class="auth-footnote">
          Already have a reset token?
          <button type="button" class="link-btn" data-auth-switch="confirm-reset">Enter token &amp; new password</button>
        </p>
      </form>

      <!-- CONFIRM RESET PANEL -->
      <form class="auth-panel" id="form-confirm-reset" data-auth-panel="confirm-reset" hidden novalidate>
        <p class="panel-intro">
          Enter your reset token and choose a new password for your account.
        </p>

        <div class="form-group">
          <label for="confirm-reset-token" class="form-label">Reset Token</label>
          <input
            type="text"
            id="confirm-reset-token"
            name="token"
            class="form-input form-input-mono"
            placeholder="64-character reset token"
            required
          >
          <p class="field-error" data-error-for="token"></p>
        </div>

        <div class="form-row-2">
          <div class="form-group">
            <label for="confirm-reset-password" class="form-label">New Password</label>
            <div class="input-password-wrap">
              <input
                type="password"
                id="confirm-reset-password"
                name="password"
                class="form-input"
                autocomplete="new-password"
                placeholder="Min 8 characters"
                required
              >
              <button type="button" class="toggle-password" data-toggle-password="confirm-reset-password" aria-label="Show password">
                Show
              </button>
            </div>
            <p class="field-error" data-error-for="password"></p>
          </div>

          <div class="form-group">
            <label for="confirm-reset-password-confirm" class="form-label">Confirm Password</label>
            <div class="input-password-wrap">
              <input
                type="password"
                id="confirm-reset-password-confirm"
                name="password_confirm"
                class="form-input"
                autocomplete="new-password"
                placeholder="Repeat new password"
                required
              >
              <button type="button" class="toggle-password" data-toggle-password="confirm-reset-password-confirm" aria-label="Show password">
                Show
              </button>
            </div>
            <p class="field-error" data-error-for="password_confirm"></p>
          </div>
        </div>

        <button type="submit" class="btn btn-primary btn-block">
          <span class="btn-label">Update Password</span>
        </button>

        <p class="auth-footnote">
          <button type="button" class="link-btn" data-auth-switch="login">Back to Sign In</button>
        </p>
      </form>
    </div>
  </div>
</div>
