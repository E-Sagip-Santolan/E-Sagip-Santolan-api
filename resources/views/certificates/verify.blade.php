<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>E-Sagip Certificate Verification</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f1f5f9;
            color: #0f172a;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .card {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
            overflow: hidden;
            border: 1px solid #e2e8f0;
        }
        .header {
            background: #1d4ed8;
            color: #ffffff;
            padding: 20px 24px;
            text-align: center;
        }
        .header .org {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            opacity: 0.9;
        }
        .header h1 {
            margin: 6px 0 0;
            font-size: 20px;
            font-weight: 700;
        }
        .body {
            padding: 24px;
        }
        .badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 16px;
        }
        .badge-valid {
            background: #dcfce7;
            color: #166534;
        }
        .badge-invalid {
            background: #fee2e2;
            color: #991b1b;
        }
        .summary {
            margin: 0 0 20px;
            font-size: 15px;
            line-height: 1.5;
            color: #334155;
        }
        .details {
            border-top: 1px solid #e2e8f0;
            padding-top: 16px;
        }
        .row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 8px 0;
            font-size: 14px;
            border-bottom: 1px solid #f1f5f9;
        }
        .row:last-child {
            border-bottom: none;
        }
        .label {
            color: #64748b;
        }
        .value {
            font-weight: 600;
            color: #0f172a;
            text-align: right;
        }
        .code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            letter-spacing: 0.04em;
        }
        .footer {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 14px 24px;
            font-size: 12px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <main class="card">
        <div class="header">
            <div class="org">{{ $issuer }}</div>
            <h1>Service-Hour E-Certificate</h1>
        </div>

        <div class="body">
            @if ($valid)
                <span class="badge badge-valid">Verified Authentic</span>
                <p class="summary">
                    This certificate is authentic and signed by {{ $issuer }}.
                </p>

                <div class="details">
                    <div class="row">
                        <span class="label">Volunteer</span>
                        <span class="value">{{ $volunteerName }}</span>
                    </div>
                    <div class="row">
                        <span class="label">Verification Code</span>
                        <span class="value code">{{ $code }}</span>
                    </div>
                    <div class="row">
                        <span class="label">Confirmed Hours</span>
                        <span class="value">{{ $totalHours }} hrs</span>
                    </div>
                    <div class="row">
                        <span class="label">Operations</span>
                        <span class="value">{{ $operationsCount }}</span>
                    </div>
                    <div class="row">
                        <span class="label">Issued</span>
                        <span class="value">{{ $issuedAtDisplay }}</span>
                    </div>
                </div>
            @elseif ($code !== null)
                <span class="badge badge-invalid">Verification Failed</span>
                <p class="summary">
                    {{ $statusMessage }}
                </p>

                <div class="details">
                    <div class="row">
                        <span class="label">Verification Code</span>
                        <span class="value code">{{ $code }}</span>
                    </div>
                </div>
            @else
                <span class="badge badge-invalid">Certificate Not Found</span>
                <p class="summary">
                    No volunteer certificate matches code <span class="code">{{ $requestedCode }}</span>.
                </p>
            @endif
        </div>

        <div class="footer">
            E-Sagip Volunteer Verification &middot; Signed with HMAC-SHA256
        </div>
    </main>
</body>
</html>
