package com.kiosco.fichaje;

import android.app.Activity;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.view.View;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

/** Muestra la página de fichaje a pantalla completa, sin barra de direcciones. */
public final class KioscoActivity extends Activity {
    private static final long REINTENTO_MS = 10000;
    private static final int FONDO = Color.parseColor("#101418");

    private static final String PAGINA_SIN_CONEXION =
            "<html><head><meta name='viewport' content='width=device-width,initial-scale=1'></head>"
            + "<body style='margin:0;height:100vh;display:flex;align-items:center;justify-content:center;"
            + "background:#101418;color:#e8e6e3;font-family:sans-serif;text-align:center'>"
            + "<div><div style='font-size:22px;margin-bottom:12px'>Sin conexión</div>"
            + "<div style='font-size:15px;opacity:.7'>Reintentando en unos segundos…</div></div></body></html>";

    private final Handler handler = new Handler(Looper.getMainLooper());
    private final Runnable recargar = new Runnable() {
        @Override
        public void run() {
            cargar();
        }
    };

    private WebView web;
    private boolean cargaFallida;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        getWindow().getDecorView().setBackgroundColor(FONDO);

        web = new WebView(this);
        web.setBackgroundColor(FONDO);
        configurar(web);
        setContentView(web);
        ocultarBarras();
        cargar();
    }

    private void configurar(WebView w) {
        WebSettings s = w.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);      // localStorage: token de la tablet y fichajes pendientes
        s.setDatabaseEnabled(true);
        s.setCacheMode(WebSettings.LOAD_DEFAULT);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setSupportZoom(false);
        s.setBuiltInZoomControls(false);
        s.setDisplayZoomControls(false);
        s.setTextZoom(100);                // ignora el tamaño de letra del sistema para no romper el diseño
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(false);

        CookieManager.getInstance().setAcceptCookie(true);

        // Sin menú de "copiar/seleccionar" al mantener apretado
        w.setLongClickable(false);
        w.setHapticFeedbackEnabled(false);
        w.setOnLongClickListener(new View.OnLongClickListener() {
            @Override
            public boolean onLongClick(View v) {
                return true;
            }
        });
        w.setOverScrollMode(View.OVER_SCROLL_NEVER);

        w.setWebChromeClient(new WebChromeClient());
        w.setWebViewClient(new WebViewClient() {
            @Override
            @SuppressWarnings("deprecation")
            public boolean shouldOverrideUrlLoading(WebView view, String url) {
                // true = bloquear: no se sale del dominio de fichaje
                return !Fichaje.HOST.equals(Uri.parse(url).getHost());
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                if (!cargaFallida) {
                    handler.removeCallbacks(recargar);
                }
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    falloDeCarga(view, "error " + error.getErrorCode() + " " + error.getDescription());
                }
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse response) {
                if (request.isForMainFrame() && response.getStatusCode() >= 500) {
                    falloDeCarga(view, "HTTP " + response.getStatusCode());
                }
            }
        });
    }

    private void cargar() {
        handler.removeCallbacks(recargar);
        cargaFallida = false;
        web.loadUrl(Fichaje.URL);
    }

    private void falloDeCarga(WebView view, String motivo) {
        Log.w(Fichaje.TAG, "No cargó la página (" + motivo + "); reintento en " + REINTENTO_MS / 1000 + " s");
        cargaFallida = true;
        view.loadDataWithBaseURL(null, PAGINA_SIN_CONEXION, "text/html", "utf-8", null);
        handler.removeCallbacks(recargar);
        handler.postDelayed(recargar, REINTENTO_MS);
    }

    /** Pantalla completa: oculta barra de estado y botones; reaparecen un momento al deslizar desde el borde. */
    @SuppressWarnings("deprecation")
    private void ocultarBarras() {
        getWindow().getDecorView().setSystemUiVisibility(
                View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
                        | View.SYSTEM_UI_FLAG_FULLSCREEN
                        | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                        | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_LAYOUT_STABLE);
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) {
            ocultarBarras();
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        ocultarBarras();
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        // Botón Inicio con la app ya abierta: solo volver a pantalla completa, sin recargar
        ocultarBarras();
        if (cargaFallida) {
            cargar();
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        CookieManager.getInstance().flush();
    }

    @Override
    @SuppressWarnings("deprecation")
    public void onBackPressed() {
        // Kiosco: "Atrás" no hace nada
    }

    @Override
    protected void onDestroy() {
        handler.removeCallbacksAndMessages(null);
        if (web != null) {
            web.destroy();
            web = null;
        }
        super.onDestroy();
    }
}
