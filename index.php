<?php
require_once 'config.php';

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    if (($_SESSION['role'] ?? '') === 'admin') { header('Location: staff/admin.php'); exit; }
    else                                       { header('Location: dashboard.php'); exit; }
}

// Public page: read-only queries. Never create/alter schema or print DB errors here.
$siteSettings = [];
$sitePrices = [];
$settingsOk = false;

try {
    $result = $conn->query("SELECT skey, sval FROM gym_settings");
    if ($result) {
        $settingsOk = true;
        while ($row = $result->fetch_assoc()) {
            $siteSettings[(string)$row['skey']] = (string)$row['sval'];
        }
        $result->close();
    }

    $result = $conn->query("SELECT duration_days, price FROM membership_plans");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $days = (int)$row['duration_days'];
            if ($days > 0) {
                $sitePrices[$days] = (float)$row['price'];
            }
        }
        $result->close();
    }
} catch (Throwable $e) {
    $siteSettings = [];
    $sitePrices = [];
    $settingsOk = false;
}

$sitePlaceholders = [
    'gym_name' => 'FitX Training Club',
    'gym_address' => 'Street, Barangay, City, Province',
    'gym_phone' => '09XX XXX XXXX',
    'gym_email' => 'hello@yourgym.com',
    'about_text' => 'FitX Training Club is a neighborhood gym where getting started is easy and staying consistent is even easier. Tell members about your story here.',
    'hours_weekday' => '0:00 AM – 0:00 PM',
    'hours_saturday' => '0:00 AM – 0:00 PM',
    'hours_sunday' => '0:00 AM – 0:00 PM',
];

if (!$settingsOk) {
    $siteSettings = array_merge($sitePlaceholders, $siteSettings);
}

$gymName = trim((string)($siteSettings['gym_name'] ?? ''));
if ($gymName === '') { $gymName = $sitePlaceholders['gym_name']; }
$gymNameParts = preg_split('/\s+/', $gymName, 2);
$gymNameFirst = $gymNameParts[0] ?? $gymName;
$gymNameRest = $gymNameParts[1] ?? '';

$siteAddress = trim((string)($siteSettings['gym_address'] ?? ''));
$sitePhone = trim((string)($siteSettings['gym_phone'] ?? ''));
$siteEmail = trim((string)($siteSettings['gym_email'] ?? ''));

$aboutText = trim((string)($siteSettings['about_text'] ?? ''));
if ($aboutText === '') { $aboutText = $sitePlaceholders['about_text']; }

$hoursWeekday = trim((string)($siteSettings['hours_weekday'] ?? ''));
$hoursSaturday = trim((string)($siteSettings['hours_saturday'] ?? ''));
$hoursSunday = trim((string)($siteSettings['hours_sunday'] ?? ''));

$storedPrices = [];
foreach ([1 => 'daily_price', 7 => 'weekly_price', 30 => 'monthly_price', 90 => 'quarterly_price', 365 => 'annual_price'] as $days => $key) {
    $rawPrice = trim((string)($siteSettings[$key] ?? ''));
    if ($rawPrice !== '' && is_numeric($rawPrice)) {
        $storedPrices[$days] = (float)$rawPrice;
    } elseif (isset($sitePrices[$days])) {
        $storedPrices[$days] = (float)$sitePrices[$days];
    }
}

if (!function_exists('site_price_label')) {
    function site_price_label($price): string
    {
        $amount = (float)$price;
        if ($amount <= 0) { return 'Ask the front desk'; }
        $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;
        return '₱' . number_format($amount, $decimals);
    }
}

$dailyPrice = (float)($storedPrices[1] ?? 0);
$weeklyPrice = (float)($storedPrices[7] ?? 0);
$monthlyPrice = (float)($storedPrices[30] ?? 0);
$quarterlyPrice = (float)($storedPrices[90] ?? 0);
$annualPrice = (float)($storedPrices[365] ?? 0);

$socialLinks = [];
foreach (['facebook_url' => 'Facebook', 'instagram_url' => 'Instagram'] as $key => $label) {
    $url = trim((string)($siteSettings[$key] ?? ''));
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) { continue; }
    if (strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') { continue; }
    $socialLinks[$label] = $url;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
  <meta name="theme-color" content="#0a0a0a"/>
  <meta name="apple-mobile-web-app-capable" content="yes"/>
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"/>
  <meta name="apple-mobile-web-app-title" content="FitX"/>
  <link rel="manifest" href="manifest.json"/>
  <link rel="apple-touch-icon" href="icons/icon-180.png"/>
  <meta name="description" content="FitX Training Club - RFID tap-in access, membership tiers and mobile app integration."/>
  <title><?= htmlspecialchars($gymName) ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"/>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg: #0a0a0a; --surface: #111111; --card: #161616; --border: #242424;
      --text: #f0f0f0; --sub: #8a8a8a; --accent: #f59e0b;
      --accent-dim: rgba(245,158,11,0.12); --green: #22c55e;
      --font: 'Plus Jakarta Sans', sans-serif;
      --nav-h: 64px;
    }
    html { scroll-behavior: smooth; -webkit-text-size-adjust: 100%; }
    body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; line-height: 1.5; overflow-x: hidden; }
    img { max-width: 100%; display: block; }
    a { color: inherit; }
    section[id] { scroll-margin-top: calc(var(--nav-h) + 8px); }
    .wrap { width: 100%; max-width: 1120px; margin: 0 auto; padding: 0 max(24px, env(safe-area-inset-left)); }

    /* ---------- NAV ---------- */
    .nav {
      position: sticky; top: 0; z-index: 100;
      height: calc(var(--nav-h) + env(safe-area-inset-top)); padding-top: env(safe-area-inset-top);
      background: rgba(10,10,10,0.82);
      -webkit-backdrop-filter: blur(12px); backdrop-filter: blur(12px);
      border-bottom: 1px solid rgba(255,255,255,0.07);
    }
    .nav-in { height: var(--nav-h); display: flex; align-items: center; gap: 28px; }
    .logo { font-size: 18px; font-weight: 800; text-decoration: none; white-space: nowrap; }
    .logo span { color: var(--accent); }
    .nav-links { display: flex; gap: 6px; margin-left: auto; list-style: none; }
    .nav-links a { display: block; padding: 8px 14px; border-radius: 8px; font-size: 14px; font-weight: 600; color: rgba(255,255,255,0.7); text-decoration: none; transition: color .15s, background .15s; }
    .nav-links a:hover { color: #fff; background: rgba(255,255,255,0.06); }
    .nav-toggle { display: none; margin-left: auto; width: 44px; height: 44px; align-items: center; justify-content: center; border-radius: 10px; border: 1px solid rgba(255,255,255,0.15); background: transparent; color: var(--text); font-size: 20px; line-height: 1; cursor: pointer; -webkit-tap-highlight-color: transparent; }

    .btn-outline, .btn-filled { padding: 9px 20px; border-radius: 8px; font-family: var(--font); font-size: 13px; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; transition: all .15s; white-space: nowrap; }
    .btn-outline { border: 1px solid rgba(255,255,255,0.2); color: var(--text); background: transparent; }
    .btn-outline:hover { border-color: rgba(255,255,255,0.5); }
    .btn-filled { background: var(--accent); color: #111; border: 1px solid var(--accent); }
    .btn-filled:hover { opacity: .88; }

    /* ---------- HERO ---------- */
    .hero { position: relative; isolation: isolate; min-height: calc(100vh - var(--nav-h)); min-height: calc(100svh - var(--nav-h)); display: flex; align-items: center; text-align: center; padding: 72px 0 96px; }
    /* fixed backgrounds are broken on iPhone/iPad, so the photo sits on its own layer instead */
    .hero-bg { position: absolute; inset: 0; z-index: -1; background: linear-gradient(rgba(0,0,0,0.78), rgba(0,0,0,0.88)), url('Fitx.jpg') center / cover no-repeat, #0a0a0a; }
    .hero-in { display: flex; flex-direction: column; align-items: center; }
    .hero-badge { display: inline-flex; align-items: center; gap: 8px; background: var(--accent-dim); border: 1px solid rgba(245,158,11,0.3); color: var(--accent); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; padding: 6px 14px; border-radius: 20px; margin-bottom: 24px; }
    .hero-title { font-size: clamp(34px, 6.5vw, 68px); font-weight: 800; line-height: 1.08; margin-bottom: 20px; max-width: 760px; letter-spacing: -0.02em; }
    .hero-title span { color: var(--accent); }
    .hero-sub { font-size: clamp(15px, 2vw, 17px); color: rgba(255,255,255,0.65); max-width: 540px; line-height: 1.7; margin-bottom: 36px; }
    .hero-btns { display: flex; gap: 12px; flex-wrap: wrap; justify-content: center; }
    .btn-hero-primary, .btn-hero-secondary { padding: 14px 32px; border-radius: 10px; font-family: var(--font); font-size: 15px; font-weight: 700; text-decoration: none; display: inline-block; transition: all .15s; }
    .btn-hero-primary { background: var(--accent); color: #111; }
    .btn-hero-primary:hover { opacity: .88; }
    .btn-hero-secondary { border: 1px solid rgba(255,255,255,0.25); color: var(--text); }
    .btn-hero-secondary:hover { border-color: rgba(255,255,255,0.6); }
    .hero-chips { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 44px; }
    .chip { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 999px; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.1); font-size: 13px; font-weight: 600; color: rgba(255,255,255,0.85); }
    .chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }

    /* ---------- SECTIONS ---------- */
    .section { padding: 88px 0; }
    .section.alt { background: var(--surface); border-top: 1px solid var(--border); border-bottom: 1px solid var(--border); }
    .eyebrow { font-size: 11px; font-weight: 700; color: var(--accent); text-transform: uppercase; letter-spacing: 1.2px; margin-bottom: 12px; }
    .h2 { font-size: clamp(26px, 4vw, 40px); font-weight: 800; line-height: 1.15; letter-spacing: -0.015em; margin-bottom: 14px; }
    .lead { color: var(--sub); font-size: 16px; line-height: 1.75; max-width: 600px; }
    .center { text-align: center; }
    .center .lead { margin-left: auto; margin-right: auto; }

    /* photo placeholders: drop a file at the path in --img and it appears automatically */
    .photo { position: relative; isolation: isolate; border-radius: 16px; overflow: hidden; aspect-ratio: 4 / 3; display: grid; place-items: center; text-align: center; padding: 16px; background: linear-gradient(135deg, #1b1b1b, #0f0f0f); border: 1px dashed rgba(255,255,255,0.2); }
    .photo::before { content: ""; position: absolute; inset: 0; z-index: 1; background-image: var(--img); background-size: cover; background-position: center; }
    .photo-label { position: relative; z-index: 0; font-size: 12px; font-weight: 600; color: var(--sub); line-height: 1.5; }
    .photo-label b { display: block; color: rgba(255,255,255,0.7); font-size: 13px; margin-bottom: 2px; }

    /* about */
    .about { display: grid; grid-template-columns: 1fr 1fr; gap: 56px; align-items: center; }
    .about .photo { aspect-ratio: 5 / 4; }
    .about-list { list-style: none; margin-top: 24px; display: grid; gap: 12px; }
    .about-list li { display: flex; gap: 12px; align-items: flex-start; font-size: 15px; color: rgba(255,255,255,0.85); }
    .about-list li::before { content: ""; width: 8px; height: 8px; margin-top: 8px; border-radius: 50%; background: var(--accent); flex-shrink: 0; }

    /* features */
    .features { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-top: 48px; }
    .feature { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 26px 22px; }
    .feature-ic { width: 44px; height: 44px; border-radius: 12px; background: var(--accent-dim); display: flex; align-items: center; justify-content: center; font-size: 21px; margin-bottom: 16px; }
    .feature h3 { font-size: 16px; font-weight: 700; margin-bottom: 6px; }
    .feature p { font-size: 14px; color: var(--sub); line-height: 1.65; }

    /* gallery */
    .gallery { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin-top: 48px; }

    /* plans */
    .plans { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-top: 48px; align-items: stretch; }
    .plan { background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 30px 26px; display: flex; flex-direction: column; position: relative; }
    .plan.pop { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent) inset; }
    .plan-tag { position: absolute; top: -12px; left: 50%; transform: translateX(-50%); background: var(--accent); color: #111; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .8px; padding: 4px 12px; border-radius: 999px; white-space: nowrap; }
    .plan-name { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--sub); margin-bottom: 8px; }
    .plan-price { font-size: 34px; font-weight: 800; letter-spacing: -0.02em; }
    .plan-price small { font-size: 14px; font-weight: 600; color: var(--sub); letter-spacing: 0; }
    .plan-note { font-size: 13px; color: var(--sub); margin: 4px 0 22px; }
    .plan ul { list-style: none; display: grid; gap: 11px; margin-bottom: 26px; flex: 1; }
    .plan li { display: flex; gap: 10px; align-items: center; font-size: 14px; color: rgba(255,255,255,0.88); }
    .plan li::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: var(--green); flex-shrink: 0; }
    .plan .btn-outline, .plan .btn-filled { width: 100%; padding: 12px; font-size: 14px; }
    .plans-foot { text-align: center; color: var(--sub); font-size: 13px; margin-top: 22px; }

    /* contact */
    .contact { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 48px; align-items: stretch; }
    .info-list { display: grid; gap: 14px; align-content: start; }
    .info { display: flex; gap: 16px; background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 18px 20px; }
    .info-ic { width: 42px; height: 42px; border-radius: 11px; background: var(--accent-dim); display: flex; align-items: center; justify-content: center; font-size: 19px; flex-shrink: 0; }
    .info h4 { font-size: 13px; font-weight: 700; color: var(--sub); text-transform: uppercase; letter-spacing: .8px; margin-bottom: 3px; }
    .info p { font-size: 15px; color: var(--text); overflow-wrap: anywhere; }
    .hours { width: 100%; border-collapse: collapse; margin-top: 4px; font-size: 14px; }
    .hours td { padding: 3px 0; color: rgba(255,255,255,0.88); }
    .hours td:last-child { text-align: right; color: var(--sub); }
    .map { aspect-ratio: auto; min-height: 320px; height: 100%; }

    /* cta + footer */
    .cta { text-align: center; padding: 72px 24px; background: linear-gradient(180deg, var(--surface), #0d0a02); border-top: 1px solid var(--border); }
    .cta .h2 { max-width: 640px; margin: 0 auto 14px; }
    .cta .lead { margin: 0 auto 30px; }
    footer { border-top: 1px solid var(--border); padding: 28px 0 calc(28px + env(safe-area-inset-bottom)); font-size: 13px; color: var(--sub); }
    .foot-in { display: flex; justify-content: space-between; gap: 16px; flex-wrap: wrap; align-items: center; }
    .foot-links { display: flex; gap: 20px; flex-wrap: wrap; }
    .foot-links a { text-decoration: none; } .foot-links a:hover { color: var(--text); }

    /* ---------- TABLET ---------- */
    @media (max-width: 1024px) {
      .features { grid-template-columns: repeat(2, 1fr); }
      .about { gap: 36px; }
      .section { padding: 72px 0; }
    }

    /* ---------- NAV COLLAPSES (phones + iPad portrait) ---------- */
    @media (max-width: 900px) {
      .nav-toggle { display: inline-flex; }
      .logo { display: inline-flex; align-items: center; gap: 4px; min-height: 44px; }
      .foot-links a { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; min-width: 44px; }
      .nav-links {
        position: fixed; left: 0; right: 0; top: calc(var(--nav-h) + env(safe-area-inset-top));
        flex-direction: column; gap: 2px; margin: 0; padding: 12px max(20px, env(safe-area-inset-left)) 20px;
        background: #0a0a0a; border-bottom: 1px solid var(--border);
        max-height: calc(100vh - var(--nav-h)); overflow-y: auto;
        transform: translateY(-8px); opacity: 0; visibility: hidden;
        transition: opacity .18s ease, transform .18s ease, visibility 0s linear .18s;
      }
      .nav.open .nav-links { transform: none; opacity: 1; visibility: visible; transition: opacity .18s ease, transform .18s ease, visibility 0s; }
      .nav-links a { padding: 14px 12px; font-size: 16px; min-height: 48px; }
      .about { grid-template-columns: 1fr; }
      .contact { grid-template-columns: minmax(0, 1fr); }
      .map { min-height: 0; height: 280px; aspect-ratio: auto; width: 100%; }
      .gallery { grid-template-columns: repeat(2, 1fr); }
      .plans { grid-template-columns: 1fr; max-width: 460px; margin-left: auto; margin-right: auto; }
      .plan.pop { order: -1; }
    }

    /* ---------- PHONE ---------- */
    @media (max-width: 600px) {
      .wrap { padding: 0 max(18px, env(safe-area-inset-left)); }
      .section { padding: 56px 0; }
      .hero { padding: 48px 0 64px; }
      .hero-btns { width: 100%; flex-direction: column; }
      .btn-hero-primary, .btn-hero-secondary { width: 100%; text-align: center; }
      .hero-chips { margin-top: 32px; }
      .features { grid-template-columns: 1fr; margin-top: 32px; }
      .gallery, .plans, .contact { margin-top: 32px; }
      .gallery { grid-template-columns: 1fr; }
      .foot-in { flex-direction: column; align-items: flex-start; }
    }
    @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } * { transition: none !important; } }
  </style>
</head>
<body>

<!-- ================= NAV ================= -->
<header class="nav" id="nav">
  <div class="wrap nav-in">
    <a href="#home" class="logo"><?= htmlspecialchars($gymNameFirst) ?><?php if ($gymNameRest !== ''): ?> <span><?= htmlspecialchars($gymNameRest) ?></span><?php endif; ?></a>

    <button type="button" class="nav-toggle" id="navToggle" aria-label="Open menu" aria-controls="navLinks" aria-expanded="false">&#9776;</button>

    <ul class="nav-links" id="navLinks">
      <li><a href="#home">Home</a></li>
      <li><a href="#about">About</a></li>
      <li><a href="#features">Why FitX</a></li>
      <li><a href="#gallery">Gallery</a></li>
      <li><a href="#plans">Plans</a></li>
      <li><a href="#contact">Contact</a></li>
    </ul>
  </div>
</header>

<main>

<!-- ================= HERO ================= -->
<section class="hero" id="home">
  <div class="hero-bg"></div>
  <div class="wrap hero-in">
    <div class="hero-badge">Tap in &middot; Train &middot; Track</div>
    <h1 class="hero-title">Your Gym. <span>Your Card.</span> Your Progress.</h1>
    <p class="hero-sub">
      Walk in with a single RFID tap, keep track of every visit, and manage your membership from your phone. FitX Training Club makes training simple.
    </p>
    <div class="hero-btns">
      <a href="#plans" class="btn-hero-primary">View Membership Plans</a>
      <a href="#contact" class="btn-hero-secondary">Visit the Club</a>
    </div>
    <div class="hero-chips">
      <span class="chip"><i></i>RFID tap-in access</span>
      <span class="chip"><i></i>Visit history in the app</span>
      <span class="chip"><i></i>Easy membership tracking</span>
    </div>
  </div>
</section>

<!-- ================= ABOUT ================= -->
<section class="section" id="about">
  <div class="wrap about">
    <div>
      <div class="eyebrow">About FitX</div>
      <h2 class="h2">A training club built around its members</h2>
      <p class="lead">
        <?= nl2br(htmlspecialchars($aboutText)) ?>
      </p>
      <ul class="about-list">
        <li>Clean, well-equipped training floor</li>
        <li>Friendly staff who know your name</li>
        <li>Contactless entry with your RFID card or fob</li>
      </ul>
    </div>
    <!-- PHOTO: save your picture as images/about.jpg -->
    <div class="photo" style="--img:url('images/about.jpg')">
      <div class="photo-label"><b>About photo</b>Save your picture as<br>images/about.jpg</div>
    </div>
  </div>
</section>

<!-- ================= FEATURES ================= -->
<section class="section alt" id="features">
  <div class="wrap center">
    <div class="eyebrow">Why FitX</div>
    <h2 class="h2">Everything a modern gym should have</h2>
    <p class="lead">Less waiting at the door, more time training.</p>

    <div class="features" style="text-align:left">
      <div class="feature">
        <div class="feature-ic">&#128179;</div>
        <h3>RFID Entry</h3>
        <p>Tap your card at the front desk reader and you are in. No paper logbook, no queue.</p>
      </div>
      <div class="feature">
        <div class="feature-ic">&#128241;</div>
        <h3>Member App</h3>
        <p>Check your membership status and see your visit history anytime from your phone.</p>
      </div>
      <div class="feature">
        <div class="feature-ic">&#128197;</div>
        <h3>Easy Renewals</h3>
        <p>Your plan and validity are recorded in one place, so staff can renew you in moments.</p>
      </div>
      <div class="feature">
        <div class="feature-ic">&#127947;</div>
        <h3>Train Your Way</h3>
        <p>Log your workouts and follow your own progress at your own pace.</p>
      </div>
    </div>
  </div>
</section>

<!-- ================= GALLERY ================= -->
<section class="section" id="gallery">
  <div class="wrap center">
    <div class="eyebrow">Inside the Club</div>
    <h2 class="h2">Take a look around</h2>
    <p class="lead">A peek at the space where you will be training.</p>

    <!-- PHOTOS: save pictures as images/gym-1.jpg ... images/gym-6.jpg (or change the paths below) -->
    <div class="gallery">
      <div class="photo" style="--img:url('images/gym-1.jpg')"><div class="photo-label"><b>Photo 1</b>images/gym-1.jpg</div></div>
      <div class="photo" style="--img:url('images/gym-2.jpg')"><div class="photo-label"><b>Photo 2</b>images/gym-2.jpg</div></div>
      <div class="photo" style="--img:url('images/gym-3.jpg')"><div class="photo-label"><b>Photo 3</b>images/gym-3.jpg</div></div>
      <div class="photo" style="--img:url('images/gym-4.jpg')"><div class="photo-label"><b>Photo 4</b>images/gym-4.jpg</div></div>
      <div class="photo" style="--img:url('images/gym-5.jpg')"><div class="photo-label"><b>Photo 5</b>images/gym-5.jpg</div></div>
      <div class="photo" style="--img:url('images/gym-6.jpg')"><div class="photo-label"><b>Photo 6</b>images/gym-6.jpg</div></div>
    </div>
  </div>
</section>

<!-- ================= PLANS ================= -->
<section class="section alt" id="plans">
  <div class="wrap center">
    <div class="eyebrow">Membership Plans</div>
    <h2 class="h2">Pick the plan that fits you</h2>
    <p class="lead">Every plan includes RFID entry and the FitX member app.</p>

    <!-- EDIT: replace the plan names, prices and perks with FitX's real ones -->
    <div class="plans" style="text-align:left" data-live="site-plans">
      <div class="plan">
        <div class="plan-name">Monthly</div>
        <?php if ($monthlyPrice > 0): ?>
        <div class="plan-price"><?= htmlspecialchars(site_price_label($monthlyPrice)) ?> <small>/ month</small></div>
        <?php else: ?>
        <div class="plan-price">Ask the front desk</div>
        <?php endif; ?>
        <div class="plan-note">Pay month to month</div>
        <ul>
          <li>Full gym access</li>
          <li>RFID card entry</li>
          <li>Member app &amp; visit history</li>
        </ul>
        <a href="#contact" class="btn-outline">Ask About Monthly</a>
      </div>

      <div class="plan pop">
        <div class="plan-tag">Most popular</div>
        <div class="plan-name">Quarterly</div>
        <?php if ($quarterlyPrice > 0): ?>
        <div class="plan-price"><?= htmlspecialchars(site_price_label($quarterlyPrice)) ?> <small>/ 3 months</small></div>
        <?php else: ?>
        <div class="plan-price">Ask the front desk</div>
        <?php endif; ?>
        <div class="plan-note">Save compared to monthly</div>
        <ul>
          <li>Full gym access</li>
          <li>RFID card entry</li>
          <li>Member app &amp; visit history</li>
          <li>Discounted rate</li>
        </ul>
        <a href="#contact" class="btn-filled">Ask About Quarterly</a>
      </div>

      <div class="plan">
        <div class="plan-name">Annual</div>
        <?php if ($annualPrice > 0): ?>
        <div class="plan-price"><?= htmlspecialchars(site_price_label($annualPrice)) ?> <small>/ year</small></div>
        <?php else: ?>
        <div class="plan-price">Ask the front desk</div>
        <?php endif; ?>
        <div class="plan-note">Best value for regulars</div>
        <ul>
          <li>Full gym access</li>
          <li>RFID card entry</li>
          <li>Member app &amp; visit history</li>
          <li>Lowest rate per month</li>
        </ul>
        <a href="#contact" class="btn-outline">Ask About Annual</a>
      </div>
    </div>
    <p class="plans-foot" data-live="site-prices">Daily pass <?= htmlspecialchars(site_price_label($dailyPrice)) ?> &middot; Weekly <?= htmlspecialchars(site_price_label($weeklyPrice)) ?></p>
  </div>
</section>

<!-- ================= CONTACT ================= -->
<section class="section" id="contact">
  <div class="wrap center">
    <div class="eyebrow">Visit Us</div>
    <h2 class="h2">Find FitX Training Club</h2>
    <p class="lead">Drop by for a tour, or message us with your questions.</p>

    <div class="contact" style="text-align:left">
      <div class="info-list" data-live="site-info">
        <?php if ($siteAddress !== ''): ?>
        <div class="info">
          <div class="info-ic">&#128205;</div>
          <div><h4>Address</h4><p><?= htmlspecialchars($siteAddress) ?></p></div>
        </div>
        <?php endif; ?>
        <?php if ($sitePhone !== ''): ?>
        <div class="info">
          <div class="info-ic">&#128222;</div>
          <div><h4>Phone</h4><p><?= htmlspecialchars($sitePhone) ?></p></div>
        </div>
        <?php endif; ?>
        <?php if ($siteEmail !== ''): ?>
        <div class="info">
          <div class="info-ic">&#9993;</div>
          <div><h4>Email</h4><p><?= htmlspecialchars($siteEmail) ?></p></div>
        </div>
        <?php endif; ?>
        <div class="info">
          <div class="info-ic">&#128339;</div>
          <div style="flex:1">
            <h4>Opening Hours</h4>
            <table class="hours">
              <tr><td>Monday &ndash; Friday</td><td><?= $hoursWeekday !== '' ? nl2br(htmlspecialchars($hoursWeekday)) : '&mdash;' ?></td></tr>
              <tr><td>Saturday</td><td><?= $hoursSaturday !== '' ? nl2br(htmlspecialchars($hoursSaturday)) : '&mdash;' ?></td></tr>
              <tr><td>Sunday</td><td><?= $hoursSunday !== '' ? nl2br(htmlspecialchars($hoursSunday)) : '&mdash;' ?></td></tr>
            </table>
          </div>
        </div>
      </div>

      <!-- MAP / PHOTO: save a picture of the gym front or a map screenshot as images/location.jpg
           (or replace this block with a Google Maps <iframe> embed) -->
      <div class="photo map" style="--img:url('images/location.jpg')">
        <div class="photo-label"><b>Location photo or map</b>images/location.jpg</div>
      </div>
    </div>
  </div>
</section>

<!-- ================= CTA ================= -->
<section class="cta">
  <h2 class="h2">Ready to start training?</h2>
  <p class="lead">Membership sign-up and sign-in are handled exclusively in the FitX mobile app. Get your RFID card at the front desk, then tap in and train.</p>
  <div class="hero-btns">
    <a href="#plans" class="btn-hero-primary">View Membership Plans</a>
    <a href="#contact" class="btn-hero-secondary">Contact Us</a>
  </div>
</section>

</main>

<footer>
  <div class="wrap foot-in">
    <div>&copy; <?= date('Y') ?> <?= htmlspecialchars($gymName) ?>. All rights reserved.</div>
    <div class="foot-links">
      <a href="#about">About</a>
      <a href="#features">Why FitX</a>
      <a href="#plans">Plans</a>
      <a href="#contact">Contact</a>
      <?php if (isset($socialLinks['Facebook'])): ?>
      <a href="<?= htmlspecialchars($socialLinks['Facebook']) ?>" target="_blank" rel="noopener noreferrer">Facebook</a>
      <?php endif; ?>
      <?php if (isset($socialLinks['Instagram'])): ?>
      <a href="<?= htmlspecialchars($socialLinks['Instagram']) ?>" target="_blank" rel="noopener noreferrer">Instagram</a>
      <?php endif; ?>
    </div>
  </div>
</footer>

<script>
// Mobile menu: hamburger toggles, link tap / outside tap / Esc closes.
(function () {
  var nav = document.getElementById('nav'), btn = document.getElementById('navToggle'), links = document.getElementById('navLinks');
  if (!nav || !btn || !links) return;
  function setOpen(o) {
    nav.classList.toggle('open', o);
    btn.setAttribute('aria-expanded', o ? 'true' : 'false');
    btn.innerHTML = o ? '&#10005;' : '&#9776;';
  }
  btn.addEventListener('click', function () { setOpen(!nav.classList.contains('open')); });
  links.addEventListener('click', function (e) { if (e.target.closest('a')) setOpen(false); });
  document.addEventListener('click', function (e) { if (!nav.contains(e.target)) setOpen(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
  window.addEventListener('resize', function () { if (window.innerWidth > 900) setOpen(false); });
})();
</script>
</body>
</html>