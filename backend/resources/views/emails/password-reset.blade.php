<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f8f3ed;font-family:Arial,sans-serif;color:#34252a">
  <div style="max-width:560px;margin:40px auto;padding:32px;background:#fff;border:1px solid #eadfe0;border-radius:20px">
    <h1 style="margin:0 0 8px;color:#702f43">RentFlow</h1>
    <p style="color:#806f72">Rent Smart. Live Better.</p>
    <h2 style="margin-top:32px;color:#702f43">Reset your password</h2>
    <p>Hello {{ $recipientName }},</p>
    <p>We received a request to reset your RentFlow password. This link expires in 60 minutes and can only be used once.</p>
    <p style="margin:28px 0"><a href="{{ $resetUrl }}" style="display:inline-block;padding:13px 22px;background:#702f43;color:#fff;text-decoration:none;border-radius:10px;font-weight:bold">Reset password</a></p>
    <p>If you did not request this, you can safely ignore this email.</p>
  </div>
</body>
</html>
