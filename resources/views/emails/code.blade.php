<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1a1a1a;">
  <div style="max-width:480px;margin:0 auto;padding:32px 20px;">
    <h2 style="margin:0 0 8px;">{{ config('app.name') }}</h2>
    <p style="margin:0 0 20px;color:#555;">
      @if($purpose === 'signup')
        Use this code to verify your email and activate your account.
      @else
        Use this code to complete your sign-in.
      @endif
    </p>
    <div style="font-size:34px;letter-spacing:8px;font-weight:700;background:#fff;border:1px solid #e3e5e8;border-radius:10px;padding:18px;text-align:center;">
      {{ $code }}
    </div>
    <p style="margin:20px 0 0;color:#777;font-size:13px;">
      This code expires in {{ $ttl }} minutes. If you didn’t request it, you can ignore this email.
    </p>
  </div>
</body>
</html>
