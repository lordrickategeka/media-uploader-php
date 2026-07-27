<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Media Uploader Settings</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; max-width: 560px; margin: 48px auto; padding: 0 20px; color: #1a1a1a; }
        h1 { font-size: 18px; margin-bottom: 4px; }
        p.hint { color: #666; font-size: 13px; margin-top: 0; }
        label { display: block; font-size: 13px; font-weight: 600; margin: 18px 0 6px; }
        input[type=text], input[type=password], input[type=url] {
            width: 100%; box-sizing: border-box; padding: 8px 10px; font-size: 14px;
            border: 1px solid #ccc; border-radius: 6px;
        }
        .field-hint { font-size: 12px; color: #777; margin-top: 4px; }
        .actions { margin-top: 24px; display: flex; gap: 10px; }
        button { padding: 8px 16px; font-size: 14px; border-radius: 6px; border: 1px solid #ccc; background: #f5f5f5; cursor: pointer; }
        button.primary { background: #2563eb; color: #fff; border-color: #2563eb; }
        .status { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 8px 12px; border-radius: 6px; font-size: 13px; margin-bottom: 16px; }
        .errors { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 8px 12px; border-radius: 6px; font-size: 13px; margin-bottom: 16px; }
        .errors ul { margin: 0; padding-left: 18px; }
    </style>
</head>
<body>
    <h1>Media Uploader Settings</h1>
    <p class="hint">Credentials this app uses to talk to the media-upload server — issued from that server's admin panel (Partners &rarr; your partner &rarr; view/rotate secret).</p>

    @if (session('status'))
        <div class="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="errors">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('media-uploader.settings.update') }}">
        @csrf

        <label for="base_url">Base URL</label>
        <input type="url" id="base_url" name="base_url" value="{{ old('base_url', $baseUrl) }}" placeholder="https://your-server.example.com" required>

        <label for="api_key">API key</label>
        <input type="text" id="api_key" name="api_key" value="{{ old('api_key', $apiKey) }}" required>

        <label for="api_secret">API secret</label>
        <input type="password" id="api_secret" name="api_secret" placeholder="{{ $apiSecretSet ? '•••••••••••••••• (unchanged)' : '' }}">
        <p class="field-hint">
            @if ($apiSecretSet)
                Leave blank to keep the currently stored secret.
            @else
                Required for initial setup.
            @endif
        </p>

        <div class="actions">
            <button type="submit" class="primary">Save</button>
            <button type="submit" formaction="{{ route('media-uploader.settings.test') }}">Test connection</button>
        </div>
    </form>
</body>
</html>
