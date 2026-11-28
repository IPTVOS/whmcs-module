{* IPTV OS – the line's access data in the client area. Restyle freely: the
   variables are listed in the module's README. The QR code is made inside
   WHMCS (no outside service sees the login). *}
<div class="iptvos-access">
{if $error}
  <div class="alert alert-warning">{$error|escape}</div>
{else}
  <style>
    .iptvos-access .iptvos-row { display: flex; gap: .5rem; align-items: center; margin-bottom: .5rem; }
    .iptvos-access .iptvos-row label { flex: 0 0 9rem; margin: 0; font-weight: 600; }
    .iptvos-access .iptvos-row input { flex: 1 1 auto; min-width: 0; font-family: monospace; }
    .iptvos-access .iptvos-qr { text-align: center; margin: 1rem 0; }
    .iptvos-access .iptvos-qr svg { max-width: 100%; height: auto; }
  </style>

  <h3>Your TV access</h3>
  <p>
    Status: <strong>{if $status == 'active' && $expired}expired{else}{$status|escape}{/if}</strong>
    &middot; Package: <strong>{$package|escape}</strong>
    &middot; Expires: <strong>{$expires|escape}</strong>
    &middot; Connections: <strong>{if $max_connections == 0}unlimited{else}{$max_connections}{/if}</strong>
  </p>

  {if $kind == 'mag'}
    <div class="iptvos-row"><label>Portal URL</label><input type="text" class="form-control" readonly value="{$portal|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>
    {if $mac_list}<div class="iptvos-row"><label>MAC address</label><input type="text" class="form-control" readonly value="{$mac_list|escape}"></div>{/if}
  {else}
    <h4>Xtream Codes login</h4>
    <div class="iptvos-row"><label>Server</label><input type="text" class="form-control" readonly value="{$server|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>
    <div class="iptvos-row"><label>Username</label><input type="text" class="form-control" readonly value="{$username|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>
    <div class="iptvos-row"><label>Password</label><input type="password" class="form-control iptvos-secret" readonly value="{$password|escape}"><button type="button" class="btn btn-default iptvos-show">Show</button><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>

    <h4>Playlists</h4>
    {if $m3u_plus}<div class="iptvos-row"><label>M3U Plus</label><input type="text" class="form-control" readonly value="{$m3u_plus|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>{/if}
    {if $m3u}<div class="iptvos-row"><label>M3U</label><input type="text" class="form-control" readonly value="{$m3u|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>{/if}
    {if $enigma2}<div class="iptvos-row"><label>Enigma2</label><input type="text" class="form-control" readonly value="{$enigma2|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>{/if}
    {if $enigma2_script}<div class="iptvos-row"><label>Enigma2 script</label><input type="text" class="form-control" readonly value="{$enigma2_script|escape}"><button type="button" class="btn btn-default iptvos-copy">Copy</button></div>{/if}
  {/if}

  {if $qr_svg}
    <div class="iptvos-qr">
      {$qr_svg}
      <div><small>{if $kind == 'mag'}Scan for the portal URL.{else}Scan with your player app for the M3U Plus playlist.{/if}</small></div>
    </div>
  {/if}

  <p><small>Keep these details private: anyone with them can watch on your account. "Reset password" in the menu gives you a new password.</small></p>

  <script>
  (function () {
    var root = document.currentScript.parentNode;
    root.querySelectorAll('.iptvos-copy').forEach(function (b) {
      b.addEventListener('click', function () {
        var input = b.parentNode.querySelector('input');
        var done = function () { var t = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = t; }, 1500); };
        if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done); }
        else { var type = input.type; input.type = 'text'; input.select(); document.execCommand('copy'); input.type = type; done(); }
      });
    });
    root.querySelectorAll('.iptvos-show').forEach(function (b) {
      b.addEventListener('click', function () {
        var input = b.parentNode.querySelector('input');
        input.type = input.type === 'password' ? 'text' : 'password';
        b.textContent = input.type === 'password' ? 'Show' : 'Hide';
      });
    });
  })();
  </script>
{/if}
</div>
