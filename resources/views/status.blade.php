<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    <title>Service Status - {{ config('app.name') }}</title>
    <meta content="Live operational status for {{ config('app.name') }} services." name="description">
    <link href="{{ asset('ui/css/assets/img/fav.png') }}" rel="icon" type="image/png">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap"
        rel="stylesheet">
    <link href="{{ asset('ui/css/assets/vendor/bootstrap-icons/bootstrap-icons.css') }}" rel="stylesheet">
    <style>
        :root {
            --primary: #F7931A;
            --primary-dark: #E8841A;
            --text-dark: #1e293b;
            --text-gray: #64748b;
            --bg-light: #f8fafc;
            --white: #ffffff;
            --border: #e2e8f0;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --partial: #f97316;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: var(--text-dark);
            background: var(--bg-light);
            line-height: 1.6;
        }

        .navbar {
            background: var(--white);
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
            padding: 1rem 0;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .container {
            width: min(960px, calc(100% - 2rem));
            margin: 0 auto;
        }

        .nav-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            text-decoration: none;
            font-weight: 700;
            font-size: 1.25rem;
            color: var(--text-dark);
        }

        .logo img {
            height: 40px;
            width: 40px;
            border-radius: 50%;
        }

        .nav-links {
            display: flex;
            gap: 1rem;
            align-items: center;
        }

        .nav-links a {
            color: var(--text-gray);
            text-decoration: none;
            font-weight: 500;
            font-size: 0.95rem;
        }

        .nav-links a:hover { color: var(--primary); }

        .page-hero {
            background: linear-gradient(135deg, #F7931A 0%, #FFA64D 100%);
            color: white;
            padding: 3rem 0 2.5rem;
            text-align: center;
        }

        .page-hero h1 {
            font-size: clamp(1.75rem, 4vw, 2.25rem);
            font-weight: 800;
            margin-bottom: 0.5rem;
        }

        .page-hero p { opacity: 0.95; }

        .overall-banner {
            margin: -1.5rem auto 1.5rem;
            width: min(960px, calc(100% - 2rem));
            background: var(--white);
            border-radius: 1rem;
            padding: 1.25rem 1.5rem;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.08);
            display: flex;
            justify-content: space-between;
            gap: 1rem;
            align-items: center;
            flex-wrap: wrap;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            border-radius: 999px;
            padding: 0.35rem 0.85rem;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .badge .dot {
            width: 0.55rem;
            height: 0.55rem;
            border-radius: 50%;
            background: currentColor;
        }

        .status-operational { color: #065f46; background: #d1fae5; }
        .status-degraded_performance { color: #92400e; background: #fef3c7; }
        .status-partial_outage { color: #9a3412; background: #ffedd5; }
        .status-major_outage { color: #991b1b; background: #fee2e2; }

        .section {
            width: min(960px, calc(100% - 2rem));
            margin: 0 auto 2rem;
        }

        .section h2 {
            font-size: 1.25rem;
            margin-bottom: 1rem;
            color: var(--text-dark);
        }

        .service-list, .incident-list {
            background: var(--white);
            border-radius: 1rem;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
            overflow: hidden;
        }

        .service-row, .incident-row {
            padding: 1.1rem 1.25rem;
            border-bottom: 1px solid var(--border);
            display: grid;
            gap: 0.5rem;
        }

        .service-row:last-child, .incident-row:last-child { border-bottom: none; }

        .service-top {
            display: flex;
            justify-content: space-between;
            gap: 1rem;
            align-items: center;
            flex-wrap: wrap;
        }

        .service-name { font-weight: 600; }
        .service-desc, .meta, .incident-message { color: var(--text-gray); font-size: 0.9rem; }

        .meta {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem 1.25rem;
        }

        .empty {
            padding: 1.5rem;
            color: var(--text-gray);
            text-align: center;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            margin-top: 1rem;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            border-radius: 0.65rem;
            padding: 0.7rem 1rem;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.95rem;
        }

        .btn-primary {
            background: var(--primary);
            color: white;
        }

        .btn-secondary {
            background: white;
            color: var(--text-dark);
            border: 1px solid var(--border);
        }

        .footer {
            text-align: center;
            padding: 2.5rem 1rem;
            color: var(--text-gray);
            font-size: 0.9rem;
        }

        .footer a { color: var(--primary); text-decoration: none; }

        @media (max-width: 640px) {
            .service-top { align-items: flex-start; flex-direction: column; }
        }
    </style>
</head>

<body>
    @php
        $overall = $snapshot['status'] ?? 'major_outage';
        $overallLabel = $statusLabels[$overall] ?? ucfirst(str_replace('_', ' ', $overall));
    @endphp

    <nav class="navbar">
        <div class="container nav-inner">
            <a href="{{ url('/') }}" class="logo">
                <img src="{{ asset('ui/css/assets/img/logo.png') }}" alt="{{ config('app.name') }} Logo">
                <span>{{ config('app.name') }}</span>
            </a>
            <div class="nav-links">
                <a href="{{ url('/') }}">Home</a>
                <a href="{{ route('status.health') }}">JSON</a>
                <a href="{{ route('terms') }}">Terms</a>
            </div>
        </div>
    </nav>

    <section class="page-hero">
        <div class="container">
            <h1>System Status</h1>
            <p>Live health of Bit2Kwacha services for customers and monitoring partners.</p>
        </div>
    </section>

    <div class="overall-banner">
        <div>
            <div style="font-weight: 700; margin-bottom: 0.35rem;">Current platform status</div>
            <div class="meta">
                <span>Checked {{ \Illuminate\Support\Carbon::parse($snapshot['checked_at'])->diffForHumans() }}</span>
                <span>Updated {{ $snapshot['updated_at'] }}</span>
            </div>
        </div>
        <span class="badge status-{{ $overall }}">
            <span class="dot"></span>{{ $overallLabel }}
        </span>
    </div>

    <section class="section">
        <h2>Services</h2>
        <div class="service-list">
            @foreach ($snapshot['services'] as $service)
                @php
                    $label = $statusLabels[$service['status']] ?? ucfirst(str_replace('_', ' ', $service['status']));
                @endphp
                <div class="service-row">
                    <div class="service-top">
                        <div>
                            <div class="service-name">{{ $service['name'] }}</div>
                            <div class="service-desc">{{ $service['description'] }}</div>
                        </div>
                        <span class="badge status-{{ $service['status'] }}">
                            <span class="dot"></span>{{ $label }}
                        </span>
                    </div>
                    <div class="meta">
                        <span>Last checked: {{ $service['last_checked_at'] }}</span>
                        <span>
                            24h uptime:
                            {{ $service['uptime_percentage_24h'] === null ? 'Collecting data' : number_format($service['uptime_percentage_24h'], 2) . '%' }}
                        </span>
                        <span>
                            7d uptime:
                            {{ $service['uptime_percentage_7d'] === null ? 'Collecting data' : number_format($service['uptime_percentage_7d'], 2) . '%' }}
                        </span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="section">
        <h2>Incident history</h2>
        <div class="incident-list">
            @forelse ($snapshot['incidents'] as $incident)
                <div class="incident-row">
                    <div class="service-top">
                        <div class="service-name">{{ $incident['title'] }}</div>
                        <span class="badge status-{{ $incident['impact'] ?? 'partial_outage' }}">
                            <span class="dot"></span>{{ ucfirst($incident['status']) }}
                        </span>
                    </div>
                    @if (!empty($incident['message']))
                        <p class="incident-message">{{ $incident['message'] }}</p>
                    @endif
                    <div class="meta">
                        <span>Started: {{ $incident['started_at'] ?? '—' }}</span>
                        <span>Resolved: {{ $incident['resolved_at'] ?? 'Ongoing' }}</span>
                        @if (!empty($incident['affected_services']))
                            <span>Affected: {{ implode(', ', $incident['affected_services']) }}</span>
                        @endif
                    </div>
                </div>
            @empty
                <div class="empty">No recent incidents. All clear.</div>
            @endforelse
        </div>

        <div class="actions">
            <a class="btn btn-primary" href="{{ $snapshot['support_url'] }}">
                <i class="bi bi-envelope"></i> Contact support
            </a>
            <a class="btn btn-secondary" href="{{ route('status.health') }}" target="_blank" rel="noopener">
                <i class="bi bi-braces"></i> Machine-readable health JSON
            </a>
        </div>
    </section>

    <footer class="footer">
        <p>&copy; {{ date('Y') }} {{ config('app.name') }}. All Rights Reserved</p>
        <p style="margin-top: 0.5rem;">
            <a href="{{ route('terms') }}">Privacy Policy &amp; Terms</a>
            ·
            <a href="{{ route('status.page') }}">Status</a>
        </p>
        <p style="margin-top: 0.5rem;">Olympia, 14 Zambezi road, Lusaka, LSK 10101 | info@bit2kwacha.info</p>
    </footer>
</body>

</html>
