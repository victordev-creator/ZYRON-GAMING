/* ZYRON GAMING - service worker.
   Sube el numero de VERSION cada vez que publiques cambios para que los telefonos se actualicen. */
const VERSION = "zyron-v64";
const SHELL = [
  "./", "index.html", "manifest.webmanifest",
  "pages/torneos.html", "pages/torneo.html", "pages/ranking.html", "pages/calendario.html", "pages/ganadores.html", "pages/perfil.html", "pages/reportar.html", "pages/guia.html", "pages/faq.html", "pages/contacto.html", "pages/tienda.html", "pages/planes.html", "pages/servicios.html", "pages/noticias.html", "pages/social.html",
  "pages/patrocinantes.html", "pages/transmite.html", "pages/miembros.html", "pages/login.html", "pages/pagos.html", "pages/comunidad.html", "pages/terminos.html",
  "assets/css/styles.css", "assets/css/premium.css", "assets/css/app.css", "assets/css/panel.css",
  "assets/img/social/instagram.png", "assets/img/social/google.png", "assets/img/social/gmail.png", "assets/img/social/discord-w.png", "assets/img/social/huella.png", "assets/img/social/huella-red.png", "assets/img/social/discord.png", "assets/img/social/facebook.png", "assets/img/social/youtube.png", "assets/img/social/whatsapp.png", "assets/js/core/app.js", "assets/js/core/api.js", "assets/js/core/auth.js", "assets/js/core/guia.js", "assets/js/core/pagos.js", "assets/js/core/data.js", "assets/js/core/fx.js", "assets/js/core/a11y.js", "assets/js/core/notify.js", "assets/js/pages/pages.js", "assets/js/pages/extra.js",
  "assets/img/brand/logo.png", "assets/img/brand/wordmark.png",
  "assets/icons/icon-192.png", "assets/icons/icon-512.png", "assets/icons/icon-maskable-512.png", "assets/icons/apple-touch-icon.png", "assets/icons/favicon-32.png"
];

self.addEventListener("install", (e) => {
  e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener("activate", (e) => {
  e.waitUntil(
    caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (e) => {
  const req = e.request;
  if (req.method !== "GET") return;
  const url = new URL(req.url);

  /* Datos privados y paneles: siempre a la red, nunca en caché */
  if (/\/(api|panel)\//.test(url.pathname)) return;

  /* Paginas: red primero, y si no hay conexion, la copia guardada */
  if (req.mode === "navigate") {
    e.respondWith(
      fetch(req).then((res) => {
        const copy = res.clone();
        caches.open(VERSION).then((c) => c.put(req, copy));
        return res;
      }).catch(() => caches.match(req, { ignoreSearch: true }).then((r) => r || caches.match("index.html")))
    );
    return;
  }

  /* Archivos propios y tipografias: copia guardada primero, se refresca en segundo plano */
  const own = url.origin === location.origin;
  const fonts = url.hostname === "fonts.googleapis.com" || url.hostname === "fonts.gstatic.com";
  if (own || fonts) {
    e.respondWith(
      caches.match(req).then((hit) => {
        const net = fetch(req).then((res) => {
          if (res && (res.ok || res.type === "opaque")) {
            const copy = res.clone();
            caches.open(VERSION).then((c) => c.put(req, copy));
          }
          return res;
        }).catch(() => hit);
        return hit || net;
      })
    );
  }
});
