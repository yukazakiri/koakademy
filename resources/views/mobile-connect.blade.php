<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect KoAkademy Mobile — {{ $schoolName }}</title>
    <style>
        :root {
            --accent: {{ $primaryColor }};
            --bg: #f6f4f0;
            --card: #ffffff;
            --text: #1c1917;
            --muted: #57534e;
            --border: #e7e5e4;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            background: var(--bg);
            color: var(--text);
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            line-height: 1.5;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 24px;
            padding: 32px 28px;
            text-align: center;
            box-shadow: 0 12px 32px rgba(28, 25, 23, 0.06);
        }
        .logo {
            width: 56px;
            height: 56px;
            object-fit: contain;
            border-radius: 14px;
            margin-bottom: 12px;
        }
        h1 {
            margin: 0 0 6px;
            font-size: 1.35rem;
            font-weight: 700;
            letter-spacing: -0.01em;
        }
        .subtitle {
            margin: 0 0 22px;
            color: var(--muted);
            font-size: 0.94rem;
        }
        .qr-wrap {
            display: inline-flex;
            padding: 14px;
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 18px;
            margin-bottom: 18px;
        }
        .qr-wrap img {
            width: 220px;
            height: 220px;
            display: block;
        }
        .cta {
            display: inline-block;
            width: 100%;
            padding: 13px 18px;
            border-radius: 14px;
            background: var(--accent);
            color: #ffffff;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.98rem;
            margin-bottom: 16px;
        }
        .cta:active {
            box-shadow: inset 0 0 0 100vmax rgba(0, 0, 0, 0.18);
            transition: none;
        }
        .server-box {
            padding: 10px 14px;
            background: #f5f5f4;
            border-radius: 12px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 0.82rem;
            color: var(--text);
            word-break: break-all;
            margin-bottom: 18px;
        }
        .steps {
            margin: 0;
            padding-left: 18px;
            text-align: left;
            color: var(--muted);
            font-size: 0.88rem;
        }
        .steps li + li {
            margin-top: 6px;
        }
    </style>
</head>
<body>
    <main class="card">
        <img class="logo" src="{{ $logoUrl }}" alt="{{ $schoolName }} logo">
        <h1>{{ $schoolName }}</h1>
        <p class="subtitle">Connect your Android phone or tablet in seconds.</p>

        <div class="qr-wrap">
            <img src="{{ $qrDataUri }}" alt="QR code to connect {{ $schoolName }} in KoAkademy Mobile">
        </div>

        <a class="cta" href="{{ $deepLink }}">Open in KoAkademy Mobile</a>

        <div class="server-box">{{ $serverUrl }}</div>

        <ol class="steps">
            <li>Open the KoAkademy Mobile app on your device.</li>
            <li>Tap <strong>Scan Campus QR</strong> or paste the server URL above.</li>
            <li>Sign in with your student or faculty account.</li>
        </ol>
    </main>
</body>
</html>
