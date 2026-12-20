{{-- Mail programs need tables and inline styles. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e4e4e7;">
    <tr>
        <td style="padding:24px 24px 0;">
            <h1 style="margin:0;font-size:22px;line-height:28px;">{{ config('app.name') }} report</h1>
            <p style="margin:4px 0 0;color:#52525b;">{{ $created }}</p>
        </td>
    </tr>
    @foreach ($sections as $section)
        <tr>
            <td style="padding:24px 24px 0;">
                <h2 style="margin:0;font-size:16px;line-height:22px;color:#0f766e;">{{ $section['title'] }}</h2>
                @isset($section['note'])
                    <p style="margin:2px 0 0;font-size:12px;line-height:16px;color:#52525b;">{{ $section['note'] }}</p>
                @endisset
                @isset($section['error'])
                    <p style="margin:8px 0 0;color:#b91c1c;">{{ $section['error'] }}</p>
                @elseif (! $section['rows'])
                    <p style="margin:8px 0 0;color:#52525b;">None</p>
                @else
                    <table width="100%" cellpadding="0" cellspacing="0" style="margin-top:8px;border-collapse:collapse;">
                        @foreach ($section['rows'] as $label => $count)
                            <tr>
                                <td style="padding:6px 8px 6px 0;border-top:1px solid #e4e4e7;word-break:break-word;">{{ $label }}</td>
                                <td align="right" style="padding:6px 0;border-top:1px solid #e4e4e7;font-weight:bold;white-space:nowrap;">{{ number_format($count, 0, '.', ' ') }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endisset
            </td>
        </tr>
    @endforeach
    <tr>
        <td style="padding:24px;font-size:12px;line-height:16px;color:#52525b;">
            Sent by {{ config('app.name') }}. The schedule and the recipients are set in the panel: Settings, Reporting.
        </td>
    </tr>
</table>
</body>
</html>
