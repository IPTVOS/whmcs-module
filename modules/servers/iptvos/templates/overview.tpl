{* IPTV OS – the line's access data in the client area. Restyle freely: the
   variables are listed in the module's README, the texts are $lang (the
   module's lang/<code>.php in the client's language). The QR code is made
   inside WHMCS (no outside service sees the login). *}
<div class="iptvos-access" data-copied="{$lang.copied|escape}" data-show="{$lang.show|escape}" data-hide="{$lang.hide|escape}">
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

  <h3>{$lang.title|escape}</h3>
  <p>
    {$lang.status|escape}: <strong>{$status_text|escape}</strong>
    &middot; {$lang.package|escape}: <strong>{$package|escape}</strong>
    &middot; {$lang.expires|escape}: <strong>{$expires|escape}</strong>
    &middot; {$lang.connections|escape}: <strong>{if $max_connections == 0}{$lang.unlimited|escape}{else}{$max_connections}{/if}</strong>
  </p>

  {if $kind == 'mag'}
    <div class="iptvos-row"><label>{$lang.portal|escape}</label><input type="text" class="form-control" readonly value="{$portal|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>
    {if $mac_list}<div class="iptvos-row"><label>{$lang.mac|escape}</label><input type="text" class="form-control" readonly value="{$mac_list|escape}"></div>{/if}
  {else}
    <h4>{$lang.xtream|escape}</h4>
    <div class="iptvos-row"><label>{$lang.server|escape}</label><input type="text" class="form-control" readonly value="{$server|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>
    <div class="iptvos-row"><label>{$lang.username|escape}</label><input type="text" class="form-control" readonly value="{$username|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>
    <div class="iptvos-row"><label>{$lang.password|escape}</label><input type="password" class="form-control iptvos-secret" readonly value="{$password|escape}"><button type="button" class="btn btn-default iptvos-show">{$lang.show|escape}</button><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>

    <h4>{$lang.playlists|escape}</h4>
    {if $m3u_plus}<div class="iptvos-row"><label>{$lang.m3u_plus|escape}</label><input type="text" class="form-control" readonly value="{$m3u_plus|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>{/if}
    {if $m3u}<div class="iptvos-row"><label>{$lang.m3u|escape}</label><input type="text" class="form-control" readonly value="{$m3u|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>{/if}
    {if $enigma2}<div class="iptvos-row"><label>{$lang.enigma2|escape}</label><input type="text" class="form-control" readonly value="{$enigma2|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>{/if}
    {if $enigma2_script}<div class="iptvos-row"><label>{$lang.enigma2_script|escape}</label><input type="text" class="form-control" readonly value="{$enigma2_script|escape}"><button type="button" class="btn btn-default iptvos-copy">{$lang.copy|escape}</button></div>{/if}
  {/if}

  {if $qr_svg}
    <div class="iptvos-qr">
      {$qr_svg}
      <div><small>{if $kind == 'mag'}{$lang.qr_mag|escape}{else}{$lang.qr_m3u|escape}{/if}</small></div>
    </div>
  {/if}

  <p><small>{$lang.private|escape}</small></p>

  <script>
  (function () {
    var root = document.currentScript.parentNode;
    var text = root.dataset;
    root.querySelectorAll('.iptvos-copy').forEach(function (b) {
      b.addEventListener('click', function () {
        var input = b.parentNode.querySelector('input');
        var done = function () { var t = b.textContent; b.textContent = text.copied; setTimeout(function () { b.textContent = t; }, 1500); };
        if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done); }
        else { var type = input.type; input.type = 'text'; input.select(); document.execCommand('copy'); input.type = type; done(); }
      });
    });
    root.querySelectorAll('.iptvos-show').forEach(function (b) {
      b.addEventListener('click', function () {
        var input = b.parentNode.querySelector('input');
        input.type = input.type === 'password' ? 'text' : 'password';
        b.textContent = input.type === 'password' ? text.show : text.hide;
      });
    });
  })();
  </script>
{/if}
</div>
