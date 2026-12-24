<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
rme_start_session();

$nextTarget = rme_safe_redirect_target((string)($_POST['next'] ?? $_GET['next'] ?? ''));

$loginError = '';
if (!empty($_SESSION['rskhj_authenticated'])) {
    header('Location: ' . $nextTarget, true, 302);
    exit;
}

$hospital = rme_hospital_info();
$namaInstansi = $hospital['nama_instansi'];
$loginLogoUri = $hospital['logo_data_uri'];

if (empty($_SESSION['rskhj_login_csrf'])) {
    $_SESSION['rskhj_login_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    $username = trim((string)($_POST['usere'] ?? ''));
    $password = (string)($_POST['passworde'] ?? '');
    $validInput = $username !== '' && strlen($username) <= 50
        && $password !== '' && strlen($password) <= 50;

    if (!hash_equals((string)$_SESSION['rskhj_login_csrf'], $csrf)) {
        $loginError = 'Sesi formulir tidak valid. Muat ulang halaman dan coba lagi.';
    } elseif (!$validInput) {
        $loginError = 'User Login atau password tidak valid.';
    } else {
        $pdo = null;
        try {
            $pdo = rme_database();
        } catch (Throwable $e) {
            $loginError = 'Koneksi basis data gagal. Periksa layanan MySQL dan konfigurasi database.';
        }

        if ($pdo instanceof PDO) {
            $authenticated = false;
            $queries = [
                ["SELECT usere AS account_name FROM admin WHERE usere = AES_ENCRYPT(?, 'nur') AND passworde = AES_ENCRYPT(?, 'windi') LIMIT 1", $username, $password],
                ["SELECT id_user AS account_name FROM user WHERE id_user = AES_ENCRYPT(?, 'nur') AND password = AES_ENCRYPT(?, 'windi') LIMIT 1", $username, $password],
            ];
            foreach ($queries as [$sql, $userValue, $passwordValue]) {
                try {
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([$userValue, $passwordValue]);
                    $account = $stmt->fetchColumn();
                    if ($account !== false) {
                        $authenticated = true;
                        break;
                    }
                } catch (Throwable $e) {
                    // Coba tabel akun SIMRS lainnya jika tabel ini tidak tersedia.
                }
            }

            if ($authenticated) {
                session_regenerate_id(true);
                $_SESSION['rskhj_authenticated'] = true;
                $_SESSION['rskhj_username'] = $username;
                unset($_SESSION['rskhj_login_csrf']);
                header('Location: ' . $nextTarget, true, 302);
                exit;
            }
            if ($loginError === '') {
                $loginError = 'User Login atau password salah.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Login | Monitoring RME - <?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    *{box-sizing:border-box}html,body{min-height:100%;margin:0;font-family:Tahoma,Arial,sans-serif}
    body{display:grid;place-items:center;min-height:100vh;min-height:100svh;padding:clamp(12px,4vw,20px);background:#e9f0f3;overflow-x:hidden;overflow-y:auto}
    .bg{position:fixed;inset:-30%;z-index:-1;background:radial-gradient(circle at 82% 18%,rgba(245,130,32,.34) 0%,transparent 42%),linear-gradient(125deg,#0b512b 0%,#0f6e3a 52%,#16a34a 100%);opacity:.95;animation:shift 16s ease-in-out infinite alternate}
    .login-card{width:min(100%,415px);padding:34px 34px 28px;background:rgba(255,255,255,.97);border-top:4.5px solid #f58220;border-radius:16px;box-shadow:0 24px 70px rgba(6,38,24,.32)}
    .brand{text-align:center;margin-bottom:24px}.brand-icon{display:grid;place-items:center;width:58px;height:58px;margin:0 auto 14px;border-radius:18px;background:#eaf7ef;color:#0f6e3a;font-size:28px;font-weight:700}
    .brand-logo{display:block;width:auto;height:auto;max-width:150px;max-height:84px;object-fit:contain;margin:0 auto 14px}
    h1{margin:0;color:#0a4f29;font-size:24px}.brand-rs{display:inline-block;margin:8px 0 4px;padding:4px 12px;border-radius:999px;background:#fff4e8;color:#d96b0c;font-size:11.5px;font-weight:700;letter-spacing:.03em}.brand p{margin:6px 0 0;color:#64748b;font-size:13.5px}
    label{display:block;margin:16px 0 7px;color:#1e3a2f;font-size:13px;font-weight:700}
    .input-with-toggle{display:flex;width:100%;height:46px;border:1px solid #d5e2db;border-radius:8px;background:#fff;overflow:hidden;transition:border-color .18s ease,box-shadow .18s ease}
    .input-with-toggle:focus-within{border-color:#f58220;box-shadow:0 0 0 3px rgba(245,130,32,.16)}
    .input-with-toggle input{flex:1;min-width:0;height:100%;padding:0 13px;border:0;border-radius:0;background:transparent;color:#19342d;font-size:15px;outline:none}
    .toggle-visibility{display:grid;place-items:center;width:34px;height:28px;flex:0 0 34px;margin:8px 7px;border:1px solid #0f6e3a;border-radius:5px;background:#eaf7ef;color:#0f6e3a;cursor:pointer;transition:all .18s ease}
    .toggle-visibility:hover{background:#fff4e8;border-color:#f58220;color:#d96b0c}.toggle-visibility:focus-visible{outline:2px solid #f58220;outline-offset:1px}
    .toggle-visibility svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
    .actions{display:flex;gap:10px;margin-top:22px}.button{flex:1;height:44px;border:0;border-radius:8px;font-weight:700;font-size:14px;cursor:pointer;transition:all .2s ease}
    .submit{background:linear-gradient(135deg,#0b512b 0%,#0f6e3a 55%,#16a34a 100%);color:#fff;box-shadow:0 6px 16px rgba(15,110,58,.26)}.submit:hover{background:linear-gradient(135deg,#d96b0c 0%,#f58220 100%);box-shadow:0 6px 16px rgba(245,130,32,.32)}.reset{background:#eef2f0;color:#475569}.reset:hover{background:#e2e8e5}
    .error{margin:0 0 12px;padding:10px 12px;border-radius:8px;background:#fff0f0;color:#a32c2c;font-size:13px;line-height:1.45}
    .foot{margin:20px 0 0;text-align:center;color:#81908c;font-size:12px}
    @keyframes shift{from{transform:translate(-3%,-2%) scale(1)}to{transform:translate(3%,2%) scale(1.08)}}
    @media(max-width:480px){.login-card{width:100%;max-width:410px;padding:clamp(22px,7vw,30px) clamp(16px,6vw,22px) 24px}.brand{margin-bottom:22px}.input-with-toggle{height:48px}.input-with-toggle input{font-size:16px}.toggle-visibility{width:40px;height:36px;flex-basis:40px;margin:5px 6px}.actions{gap:8px}.button{min-height:46px}}
    @media(prefers-reduced-motion:reduce){.bg{animation:none}}
  </style>
</head>
<body>
  <div class="bg" aria-hidden="true"></div>
  <main class="login-card">
    <header class="brand">
      <?php if ($loginLogoUri !== ''): ?>
        <img class="brand-logo" src="<?= htmlspecialchars($loginLogoUri, ENT_QUOTES, 'UTF-8') ?>" alt="Logo rumah sakit">
      <?php else: ?>
        <div class="brand-icon" aria-hidden="true">+</div>
      <?php endif; ?>
      <h1>Monitoring RME</h1>
      <div class="brand-rs"><?= htmlspecialchars($namaInstansi, ENT_QUOTES, 'UTF-8') ?></div>
      <p>Masuk menggunakan akun SIMRS KHANZA Anda</p>
    </header>
    <?php if ($loginError !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <form method="post" action="<?= htmlspecialchars(rme_base_url() . '/login.php', ENT_QUOTES, 'UTF-8') ?>" autocomplete="on">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['rskhj_login_csrf'], ENT_QUOTES, 'UTF-8') ?>">
      <?php if (!empty($_GET['next']) || !empty($_POST['next'])): ?>
        <input type="hidden" name="next" value="<?= htmlspecialchars($nextTarget, ENT_QUOTES, 'UTF-8') ?>">
      <?php endif; ?>
      <label for="usere">User Login</label>
      <div class="input-with-toggle">
        <input id="usere" name="usere" type="password" maxlength="50" autocomplete="username" required autofocus>
        <button class="toggle-visibility" type="button" data-target="usere" aria-label="Tampilkan User Login" aria-pressed="false" title="Tampilkan User Login">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path d="m3 3 18 18"/></svg>
        </button>
      </div>
      <label for="passworde">Password</label>
      <div class="input-with-toggle">
        <input id="passworde" name="passworde" type="password" maxlength="50" autocomplete="current-password" required>
        <button class="toggle-visibility" type="button" data-target="passworde" aria-label="Tampilkan password" aria-pressed="false" title="Tampilkan password">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path d="m3 3 18 18"/></svg>
        </button>
      </div>
      <div class="actions">
        <button class="button submit" type="submit">Log-In</button>
        <button class="button reset" type="reset">Batal</button>
      </div>
    </form>
    <p class="foot">Terintegrasi Dengan SIMRS Khanza</p>
  </main>
  <script>
    document.querySelector('form').addEventListener('submit', function() {
      const submitBtn = this.querySelector('.button.submit');
      submitBtn.disabled = true;
      submitBtn.style.opacity = '0.7';
      submitBtn.textContent = 'Memuat...';
    });

    document.querySelectorAll('.toggle-visibility').forEach((button) => {
      button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.target);
        const isVisible = input.type === 'text';
        input.type = isVisible ? 'password' : 'text';
        button.setAttribute('aria-pressed', String(!isVisible));
        button.querySelector('svg').innerHTML = isVisible
          ? '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path d="m3 3 18 18"/>'
          : '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
        const action = isVisible ? 'Tampilkan' : 'Sembunyikan';
        const field = input.name === 'usere' ? 'User Login' : 'password';
        button.setAttribute('aria-label', `${action} ${field}`);
        button.title = `${action} ${field}`;
      });
    });
  </script>
</body>
</html>
