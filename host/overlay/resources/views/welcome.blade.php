<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>STA Server — OGC SensorThings API</title>
    <style>
        :root {
            --bg: #0b1220;
            --panel: #131c2e;
            --panel-2: #18243a;
            --line: #23314c;
            --text: #e8edf6;
            --muted: #93a1bd;
            --accent: #3ddc97;
            --accent-2: #4aa8ff;
        }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body {
            margin: 0;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: var(--text);
            background:
                radial-gradient(900px 500px at 85% -10%, rgba(74,168,255,.16), transparent 60%),
                radial-gradient(700px 460px at 0% 0%, rgba(61,220,151,.12), transparent 55%),
                var(--bg);
            line-height: 1.55;
        }
        a { color: var(--accent-2); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .wrap { max-width: 980px; margin: 0 auto; padding: 0 24px; }

        header { padding: 64px 0 28px; }
        .brand { display: flex; align-items: center; gap: 12px; font-weight: 600; letter-spacing: .2px; }
        .dot {
            width: 11px; height: 11px; border-radius: 50%;
            background: var(--accent);
            box-shadow: 0 0 0 4px rgba(61,220,151,.18);
        }
        .pill {
            margin-left: auto; font-size: 12px; color: var(--muted);
            border: 1px solid var(--line); border-radius: 999px; padding: 5px 12px;
            background: rgba(255,255,255,.02);
        }
        h1 { font-size: clamp(30px, 5vw, 46px); line-height: 1.1; margin: 26px 0 14px; letter-spacing: -.5px; }
        h1 .grad {
            background: linear-gradient(90deg, var(--accent), var(--accent-2));
            -webkit-background-clip: text; background-clip: text; color: transparent;
        }
        .lead { color: var(--muted); font-size: 18px; max-width: 660px; margin: 0; }

        .cta { display: flex; flex-wrap: wrap; gap: 12px; margin: 28px 0 8px; }
        .btn {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 11px 18px; border-radius: 10px; font-weight: 600; font-size: 14px;
            border: 1px solid var(--line); color: var(--text);
            background: var(--panel-2);
        }
        .btn.primary { background: linear-gradient(90deg, var(--accent), #2fc7a0); color: #04130c; border-color: transparent; }
        .btn:hover { text-decoration: none; transform: translateY(-1px); transition: transform .12s ease; }

        section { padding: 22px 0; }
        .eyebrow { text-transform: uppercase; letter-spacing: .14em; font-size: 12px; color: var(--muted); margin: 0 0 14px; }

        .grid { display: grid; gap: 14px; grid-template-columns: repeat(3, 1fr); }
        .card {
            background: linear-gradient(180deg, var(--panel), var(--panel-2));
            border: 1px solid var(--line); border-radius: 14px; padding: 18px;
        }
        .card h3 { margin: 0 0 6px; font-size: 15px; }
        .card p { margin: 0; color: var(--muted); font-size: 13.5px; }
        .card .ic { font-size: 20px; margin-bottom: 10px; display: block; }

        .context { padding: 22px; }
        .context h3 { font-size: 16px; margin-bottom: 8px; }
        .context p { font-size: 14px; line-height: 1.65; }
        .context b { color: var(--text); font-weight: 600; }
        .context .repo { margin-top: 12px; font-size: 13px; }

        .endpoints { display: grid; gap: 10px; }
        .row {
            display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
            background: var(--panel); border: 1px solid var(--line);
            border-radius: 12px; padding: 12px 16px;
        }
        .method {
            font: 600 11px/1 ui-monospace, SFMono-Regular, Menlo, monospace;
            padding: 5px 9px; border-radius: 6px; letter-spacing: .04em;
            background: rgba(74,168,255,.14); color: var(--accent-2);
        }
        .method.post { background: rgba(61,220,151,.14); color: var(--accent); }
        code, .path {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 13.5px; color: var(--text);
        }
        .row .desc { color: var(--muted); font-size: 13px; margin-left: auto; }

        .tags { display: flex; flex-wrap: wrap; gap: 8px; }
        .tag {
            font-size: 12.5px; color: var(--muted);
            border: 1px solid var(--line); background: rgba(255,255,255,.02);
            padding: 6px 11px; border-radius: 8px;
        }
        .tag b { color: var(--text); font-weight: 600; }

        footer {
            border-top: 1px solid var(--line); margin-top: 18px;
            padding: 26px 0 56px; color: var(--muted); font-size: 13px;
            display: flex; flex-wrap: wrap; gap: 8px 18px; align-items: center;
        }
        footer .sep { opacity: .4; }

        @media (max-width: 720px) {
            .grid { grid-template-columns: 1fr; }
            header { padding-top: 44px; }
            .row .desc { margin-left: 0; width: 100%; }
        }
    </style>
</head>
<body>
    <div class="wrap">
        <header>
            <div class="brand">
                <span class="dot"></span> STA Server
                <span class="pill">SensorThings API · {{ $prefix }}</span>
            </div>
            <h1>Sensor data, <span class="grad">standards-compliant</span> by design.</h1>
            <p class="lead">
                An OGC SensorThings API v1.1 server for ingesting, storing and querying
                time-series observations from connected devices — built on a
                TimescaleDB + PostGIS data layer.
            </p>
            <div class="cta">
                <a class="btn primary" href="{{ $baseUrl }}/">Service root</a>
                <a class="btn" href="{{ $baseUrl }}/health">Health probe</a>
            </div>
        </header>

        <section>
            <p class="eyebrow">What it does</p>
            <div class="grid">
                <div class="card">
                    <span class="ic">📡</span>
                    <h3>Observations at scale</h3>
                    <p>High-volume time-series readings on a TimescaleDB hypertable, queryable through the OGC entity model.</p>
                </div>
                <div class="card">
                    <span class="ic">🌍</span>
                    <h3>Geospatial aware</h3>
                    <p>Things, Locations and Features of Interest backed by PostGIS for spatial filtering and navigation.</p>
                </div>
                <div class="card">
                    <span class="ic">🔐</span>
                    <h3>Token secured</h3>
                    <p>Personal-access-token auth via Laravel Sanctum, with read/write gates on every entity set.</p>
                </div>
            </div>
        </section>

        <section>
            <p class="eyebrow">Quick reference</p>
            <div class="endpoints">
                <div class="row">
                    <span class="method">GET</span>
                    <span class="path">{{ $prefix }}/</span>
                    <span class="desc">Service capabilities document</span>
                </div>
                <div class="row">
                    <span class="method">GET</span>
                    <span class="path">{{ $prefix }}/health</span>
                    <span class="desc">Liveness probe — no auth required</span>
                </div>
                <div class="row">
                    <span class="method">GET</span>
                    <span class="path">{{ $prefix }}/stats</span>
                    <span class="desc">Entity row counts for dashboards</span>
                </div>
                <div class="row">
                    <span class="method post">POST</span>
                    <span class="path">{{ $prefix }}/auth/login</span>
                    <span class="desc">Obtain an access token</span>
                </div>
            </div>
        </section>

        <section>
            <p class="eyebrow">Entity model</p>
            <div class="tags">
                <span class="tag"><b>Things</b></span>
                <span class="tag"><b>Locations</b></span>
                <span class="tag"><b>Sensors</b></span>
                <span class="tag"><b>ObservedProperties</b></span>
                <span class="tag"><b>Datastreams</b></span>
                <span class="tag"><b>Observations</b></span>
                <span class="tag"><b>FeaturesOfInterest</b></span>
                <span class="tag"><b>HistoricalLocations</b></span>
                <span class="tag"><b>DeviceModels</b></span>
                <span class="tag"><b>Configurations</b></span>
                <span class="tag"><b>TaskingCapabilities</b></span>
                <span class="tag"><b>Tasks</b></span>
            </div>
        </section>

        <section>
            <p class="eyebrow">Project context</p>
            <div class="card context">
                <h3>Built for the Geonovum Testbed Sensordata 2026</h3>
                <p>
                    A clean-room implementation of the OGC SensorThings API v1.1, extended with the
                    <b>RQ3 device-management</b> entities (OpenCitySense, by Fraunhofer IOSB) explored in the
                    Geonovum testbed. Developed by <b>Collaborall</b> alongside Fraunhofer, Clappform,
                    Geoinsights and TU&nbsp;Delft.
                </p>
                <p class="repo">
                    <a href="https://github.com/Geonovum/testbed-sensordata-2026" rel="noopener" target="_blank">
                        github.com/Geonovum/testbed-sensordata-2026 ↗
                    </a>
                </p>
            </div>
        </section>

        <footer>
            <span>OGC SensorThings API v1.1 (15-078r6)</span>
            <span class="sep">•</span>
            <span>Geonovum Testbed Sensordata 2026</span>
            <span class="sep">•</span>
            <span>TimescaleDB · PostGIS · Sanctum</span>
            <span class="sep">•</span>
            <span>© Collaborall</span>
        </footer>
    </div>
</body>
</html>
