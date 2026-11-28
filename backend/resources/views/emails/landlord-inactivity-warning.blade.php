<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f8f3ed;font-family:Arial,sans-serif;color:#34252a">
  <div style="max-width:560px;margin:40px auto;padding:32px;background:#fff;border:1px solid #eadfe0;border-radius:20px">
    <h1 style="margin:0 0 8px;color:#702f43">RentFlow</h1>
    <p style="color:#806f72">Rent Smart. Live Better.</p>
    <h2 style="margin-top:32px;color:#702f43">Keep your account active</h2>
    <p>Hello {{ $recipientName }},</p>
    <p>Your account has reached the configured inactivity warning threshold. This warning was issued on {{ $warningDate }}. Please sign in or use RentFlow by <strong>{{ $deactivationDate }}</strong> to keep your landlord account active.</p>
    <p>If you have already returned to RentFlow, your activity will cancel this warning automatically.</p>
  </div>
</body>
</html>
