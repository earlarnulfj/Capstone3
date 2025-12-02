(function () {
  const STORAGE_KEY = 'login_token_supplier';
  const urlParams = new URLSearchParams(window.location.search);
  const tokenFromUrl = urlParams.get('login_token');
  const tokenFromServer = typeof window.__supplierLoginToken === 'string' && window.__supplierLoginToken.length
    ? window.__supplierLoginToken
    : null;

  let token = tokenFromUrl || tokenFromServer || null;

  if (!token) {
    try {
      token = sessionStorage.getItem(STORAGE_KEY);
    } catch (_) {
      token = null;
    }
  }

  if (token) {
    try {
      sessionStorage.setItem(STORAGE_KEY, token);
    } catch (_) {
      // Ignore storage failures (e.g., private browsing)
    }
  }

  if (!token) {
    window.SupplierLoginToken = null;
    return;
  }

  window.SupplierLoginToken = token;

  function rewriteUrl(originalUrl, paramName) {
    if (!originalUrl) {
      return originalUrl;
    }
    const name = paramName || 'login_token';
    try {
      const absolute = new URL(originalUrl, window.location.href);
      if (absolute.origin !== window.location.origin) {
        return originalUrl;
      }
      absolute.searchParams.set(name, token);
      return absolute.toString();
    } catch (_) {
      return originalUrl;
    }
  }

  function decorateAnchor(anchor) {
    if (!anchor || !anchor.getAttribute) {
      return;
    }
    const href = anchor.getAttribute('href');
    if (!href || href === '#' || href.toLowerCase().startsWith('javascript:')) {
      return;
    }
    if (anchor.dataset && anchor.dataset.skipLoginToken === '1') {
      return;
    }
    if (anchor.dataset && anchor.dataset.logoutLink === '1') {
      const logoutUrl = rewriteUrl(href, 'token');
      if (logoutUrl && logoutUrl !== href) {
        anchor.setAttribute('href', logoutUrl);
      }
      return;
    }
    const newHref = rewriteUrl(href, 'login_token');
    if (newHref && newHref !== href) {
      anchor.setAttribute('href', newHref);
    }
  }

  function ensureFormToken(form) {
    if (!form || !form.elements) {
      return;
    }
    if (form.dataset && form.dataset.skipLoginToken === '1') {
      return;
    }
    let hidden = form.querySelector('input[name="login_token"]');
    if (!hidden) {
      hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'login_token';
      form.appendChild(hidden);
    }
    hidden.value = token;
    if (form.hasAttribute('action')) {
      const action = form.getAttribute('action');
      if (action && action.trim().length > 0) {
        const newAction = rewriteUrl(action, 'login_token');
        if (newAction && newAction !== action) {
          form.setAttribute('action', newAction);
        }
      }
    }
  }

  function decorateExistingDom() {
    document.querySelectorAll('a').forEach(decorateAnchor);
    document.querySelectorAll('form').forEach(ensureFormToken);
  }

  function observeMutations() {
    const observer = new MutationObserver((mutations) => {
      mutations.forEach((mutation) => {
        mutation.addedNodes.forEach((node) => {
          if (node.nodeType !== Node.ELEMENT_NODE) {
            return;
          }
          if (node.matches && node.matches('a')) {
            decorateAnchor(node);
          }
          if (node.matches && node.matches('form')) {
            ensureFormToken(node);
          }
          if (node.querySelectorAll) {
            node.querySelectorAll('a').forEach(decorateAnchor);
            node.querySelectorAll('form').forEach(ensureFormToken);
          }
        });
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
  }

  decorateExistingDom();
  observeMutations();

  // Patch fetch to auto-append login token
  if (typeof window.fetch === 'function') {
    const originalFetch = window.fetch;
    window.fetch = function patchedFetch(resource, init) {
      let patchedResource = resource;
      if (typeof resource === 'string') {
        patchedResource = rewriteUrl(resource, 'login_token');
      } else if (resource instanceof Request) {
        const rewritten = rewriteUrl(resource.url, 'login_token');
        if (rewritten && rewritten !== resource.url) {
          patchedResource = new Request(rewritten, resource);
        }
      }
      return originalFetch.call(this, patchedResource, init);
    };
  }

  // Patch XMLHttpRequest to include login token
  if (window.XMLHttpRequest) {
    const originalOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function patchedOpen(method, url, async, user, password) {
      const rewritten = rewriteUrl(url, 'login_token');
      return originalOpen.call(this, method, rewritten, async, user, password);
    };
  }

  // jQuery ajax prefilter support
  if (window.jQuery && typeof window.jQuery.ajaxPrefilter === 'function') {
    window.jQuery.ajaxPrefilter(function (options) {
      if (options && options.url) {
        options.url = rewriteUrl(options.url, 'login_token');
      }
    });
  }
})();

