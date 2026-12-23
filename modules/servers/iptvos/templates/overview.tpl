{* IPTV OS – the line in the client area: a summary card (state, package,
   expiry, connections, Renew / Upgrade with WHMCS' own pages) and the device
   tabs with copy buttons and a QR code. Restyle freely: the variables are
   listed in the module's README, the texts are $lang (the module's
   lang/<code>.php in the client's language). It uses no framework class, so
   it looks the same on Twenty-One, Six and Nexus; assets/iptvos-client.css
   draws it from the theme's own text colour (light and dark) and accent.
   The QR code is made inside WHMCS (no outside service sees the login). *}
<link rel="stylesheet" href="{$assets|escape}/iptvos-client.css?v={$version|escape}">
<div class="iptvos-ca" id="{$uid|escape}"{if $accent} style="--iptvos-ca-brand: {$accent|escape}"{/if}>
{if $error}
  <div class="iptvos-ca__notice" role="status">{$icons.alert}<div><strong>{$lang.error_title|escape}</strong><p>{$error|escape}</p></div></div>
{else}
  <section class="iptvos-ca__card" aria-labelledby="{$uid|escape}-title">
    <div class="iptvos-ca__head">
      <h3 class="iptvos-ca__title" id="{$uid|escape}-title">{$lang.title|escape}</h3>
      <span class="iptvos-ca__status iptvos-ca__status--{$state|escape}">{$state_text|escape}</span>
    </div>
    <dl class="iptvos-ca__facts">
      <div class="iptvos-ca__fact"><dt>{$lang.package|escape}</dt><dd>{$package|escape}<small>{$kind_text|escape}</small></dd></div>
      <div class="iptvos-ca__fact"><dt>{$lang.expires|escape}</dt><dd>{$expires_date|escape}{if $expires_rel}<small>{$expires_rel|escape}</small>{/if}
        {if $term_pct >= 0}<div class="iptvos-ca__bar{if $term_class} iptvos-ca__bar--{$term_class|escape}{/if}" role="img" aria-label="{$term_label|escape}"><span style="width: {$term_pct|escape}%"></span></div>{/if}</dd></div>
      <div class="iptvos-ca__fact"><dt>{$lang.connections|escape}</dt><dd>{$connections|escape}<small>{$lang.conn_devices|escape}</small></dd></div>
    </dl>
    {if ($invoice_url || $renew_url || $upgrade_url) && $state != 'suspended' && $state != 'expired'}{* paused or expired: the notice below has the button *}
    <div class="iptvos-ca__actions">
      {if $invoice_url}<a class="iptvos-ca__btn iptvos-ca__btn--primary" href="{$invoice_url|escape}">{$icons.invoice} {$lang.pay_invoice|escape}</a>
      {elseif $renew_url}<a class="iptvos-ca__btn iptvos-ca__btn--primary" href="{$renew_url|escape}">{$icons.renew} {$lang.renew|escape}</a>{/if}
      {if $upgrade_url}<a class="iptvos-ca__btn" href="{$upgrade_url|escape}">{$icons.up} {$lang.upgrade|escape}</a>{/if}
    </div>
    {/if}
  </section>

  {if $state == 'suspended'}
  <div class="iptvos-ca__notice" role="status">{$icons.lock}<div><strong>{$lang.suspended_title|escape}</strong>
    {if $invoice_url}<p>{$lang.suspended_invoice|escape}</p><a class="iptvos-ca__btn iptvos-ca__btn--primary iptvos-ca__btn--sm" href="{$invoice_url|escape}">{$lang.view_invoice|escape}</a>
    {else}<p>{$lang.suspended_text|escape}</p><a class="iptvos-ca__btn iptvos-ca__btn--sm" href="{$support_url|escape}">{$lang.contact|escape}</a>{/if}
  </div></div>
  {elseif $state == 'expired'}
  <div class="iptvos-ca__notice iptvos-ca__notice--expired" role="status">{$icons.alert}<div><strong>{$lang.expired_title|escape}</strong><p>{$lang.expired_text|escape}</p>
    {if $invoice_url}<a class="iptvos-ca__btn iptvos-ca__btn--primary iptvos-ca__btn--sm" href="{$invoice_url|escape}">{$lang.pay_invoice|escape}</a>
    {elseif $renew_url}<a class="iptvos-ca__btn iptvos-ca__btn--primary iptvos-ca__btn--sm" href="{$renew_url|escape}">{$lang.renew_now|escape}</a>
    {else}<a class="iptvos-ca__btn iptvos-ca__btn--sm" href="{$support_url|escape}">{$lang.contact|escape}</a>{/if}
  </div></div>
  {elseif $tabs}
  <section class="iptvos-ca__card" aria-labelledby="{$uid|escape}-setup">
    <div class="iptvos-ca__head"><h3 class="iptvos-ca__title" id="{$uid|escape}-setup">{$lang.setup|escape}</h3></div>
    <div class="iptvos-ca__tabs" role="tablist" aria-label="{$lang.device|escape}">
      {foreach $tabs as $t}<button type="button" role="tab" class="iptvos-ca__tab" id="{$t.tab_id|escape}" aria-controls="{$t.panel_id|escape}" aria-selected="{if $t.key == $tab_first}true{else}false{/if}" tabindex="{if $t.key == $tab_first}0{else}-1{/if}">{$t.icon}{$t.label|escape}</button>{/foreach}
    </div>
    {foreach $tabs as $t}
    <div class="iptvos-ca__panel{if !$t.qr} iptvos-ca__panel--wide{/if}" role="tabpanel" id="{$t.panel_id|escape}" aria-labelledby="{$t.tab_id|escape}" tabindex="0"{if $t.key != $tab_first} hidden{/if}>
      <div>
        <p class="iptvos-ca__lead">{$t.lead|escape}</p>
        {foreach $t.fields as $f}
        <div class="iptvos-ca__field"><label class="iptvos-ca__label" for="{$f.id|escape}">{$f.label|escape}</label><div class="iptvos-ca__row">
          <input class="iptvos-ca__input" id="{$f.id|escape}" type="{if $f.secret}password{else}text{/if}" readonly value="{$f.value|escape}" autocomplete="off" spellcheck="false">
          {if $f.secret}<button type="button" class="iptvos-ca__btn iptvos-ca__btn--sm" data-reveal="{$f.id|escape}" data-show="{$lang.show|escape}" data-hide="{$lang.hide|escape}" aria-pressed="false">{$icons.eye}<span>{$lang.show|escape}</span></button>{/if}
          <button type="button" class="iptvos-ca__btn iptvos-ca__btn--sm" data-copy="{$f.id|escape}" data-done="{$lang.copied|escape}" aria-label="{$f.copy_label|escape}">{$icons.copy}<span>{$lang.copy|escape}</span></button>
        </div></div>
        {/foreach}
        {if $t.mac}<div class="iptvos-ca__field"><label class="iptvos-ca__label" for="{$t.panel_id|escape}-mac">{$lang.mac_on_file|escape}</label><div class="iptvos-ca__row"><input class="iptvos-ca__input" id="{$t.panel_id|escape}-mac" type="text" readonly value="{$t.mac|escape}"></div></div>{/if}
        {if $t.no_password}<p class="iptvos-ca__lead">{$t.no_password|escape}</p>{/if}
        {if $t.steps}<ol class="iptvos-ca__steps">{foreach $t.steps as $s}<li>{$s|escape}</li>{/foreach}</ol>{/if}
      </div>
      {if $t.qr}<div class="iptvos-ca__qr"><div class="iptvos-ca__qr-img" role="img" aria-label="{$lang.qr_alt|escape}">{$t.qr}</div><p>{$t.qr_text|escape}</p></div>{/if}
    </div>
    {/foreach}
    {if $reset_url}<form class="iptvos-ca__reset" method="post" action="{$reset_url|escape}" onsubmit="return confirm(this.dataset.confirm)" data-confirm="{$lang.reset_confirm|escape}"><input type="hidden" name="token" value="{$reset_token|escape}"><button type="submit" class="iptvos-ca__btn iptvos-ca__btn--sm">{$lang.btn_reset|escape}</button></form>{/if}
  </section>
  {else}
  <div class="iptvos-ca__notice" role="status">{$icons.alert}<div><strong>{$lang.no_setup|escape}</strong><p><a href="{$support_url|escape}">{$lang.contact|escape}</a></p></div></div>
  {/if}

  <div class="iptvos-ca__foot"><p>{$lang.private|escape}</p>{if $powered}<p class="iptvos-ca__powered">{$lang.powered|escape}</p>{/if}</div>
{/if}
</div>
<script src="{$assets|escape}/iptvos-client.js?v={$version|escape}"></script>
