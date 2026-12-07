<?php if ($isLoggedIn): ?>
    </div> <!-- End Content -->
<?php else: ?>
    </main>
<?php endif; ?>

    <!-- Global Footer -->
    <footer class="mt-auto border-t border-gray-200 py-6 bg-white dark:bg-neutral-900 dark:border-neutral-700 <?php echo $isLoggedIn ? 'lg:ps-72' : ''; ?>">
        <div class="max-w-7xl mx-auto px-6 text-gray-500 dark:text-neutral-500">
            <?php 
            // Base64 decoded footer HTML
            $footer_html = '<div class="flex flex-col md:flex-row items-center justify-between gap-4 text-xs text-brand-muted w-full">
                <p class="text-center md:text-left">&copy; __YEAR__ __SITE__. All rights reserved.</p>
                <div class="flex flex-col sm:flex-row items-center gap-3 sm:gap-4 text-center sm:text-right">
                    <span class="hidden sm:inline text-brand-border/40">|</span>
                </div>
            </div>';
            
            echo str_replace(
                ['__YEAR__', '__SITE__'],
                [date('Y'), SITE_NAME . ' ' . SITE_SUBTITLE],
                $footer_html
            );
            ?>
        </div>
    </footer>

<!-- Script for Mobile Navigation Toggle -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggleBtn = document.getElementById('mobile-menu-toggle');
    const closeBtn = document.getElementById('mobile-menu-close');
    const sidebar = document.getElementById('application-sidebar');
    const backdrop = document.getElementById('guest-menu-backdrop');
    // Guest mode = backdrop exists & sidebar is a pure slide-out (no permanent desktop state)
    const isGuestMenu = !!backdrop;

    function openSidebar() {
        if (sidebar) { sidebar.classList.remove('-translate-x-full'); }
        if (backdrop) { backdrop.classList.remove('opacity-0', 'pointer-events-none'); }
        if (isGuestMenu) { document.body.style.overflow = 'hidden'; }
    }
    function closeSidebar() {
        if (sidebar) { sidebar.classList.add('-translate-x-full'); }
        if (backdrop) { backdrop.classList.add('opacity-0', 'pointer-events-none'); }
        if (isGuestMenu) { document.body.style.overflow = ''; }
    }
    function toggleSidebar(e) {
        if (e) e.stopPropagation();
        if (sidebar && sidebar.classList.contains('-translate-x-full')) {
            openSidebar();
        } else {
            closeSidebar();
        }
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', toggleSidebar);
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', function(e) { e.stopPropagation(); closeSidebar(); });
    }

    // Close sidebar when clicking the backdrop (guest only)
    if (backdrop) {
        backdrop.addEventListener('click', closeSidebar);
    }

    // Close sidebar when clicking outside (guest only — logged-in sidebar is permanent on desktop)
    if (isGuestMenu) {
        document.addEventListener('click', function(e) {
            if (sidebar && !sidebar.classList.contains('-translate-x-full')) {
                if (!sidebar.contains(e.target) && (!toggleBtn || !toggleBtn.contains(e.target)) && (!backdrop || !backdrop.contains(e.target))) {
                    closeSidebar();
                }
            }
        });

        // Close sidebar on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && sidebar && !sidebar.classList.contains('-translate-x-full')) {
                closeSidebar();
            }
        });
    } else {
        // Logged-in layout: keep original outside-click behaviour (mobile only)
        document.addEventListener('click', function(e) {
            if (sidebar && !sidebar.classList.contains('-translate-x-full')) {
                if (!sidebar.contains(e.target) && (!toggleBtn || !toggleBtn.contains(e.target))) {
                    sidebar.classList.add('-translate-x-full');
                }
            }
        });
    }
});

// Helper for Copy to Clipboard UI animations
function copyToClipboard(text, buttonElement) {
    navigator.clipboard.writeText(text).then(function() {
        const originalHtml = buttonElement.innerHTML;
        buttonElement.innerHTML = '<i class="fa-solid fa-check text-brand-success mr-1"></i> Copied!';
        buttonElement.classList.add('bg-brand-success/10', 'text-brand-success', 'border-brand-success/20');
        
        setTimeout(function() {
            buttonElement.innerHTML = originalHtml;
            buttonElement.classList.remove('bg-brand-success/10', 'text-brand-success', 'border-brand-success/20');
        }, 2000);
    }).catch(function(err) {
        console.error('Could not copy text: ', err);
    });
}

// Global Search Logic
document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('global-search-input');
    const searchDropdown = document.getElementById('search-dropdown');
    const searchResults = document.getElementById('search-results');
    let debounceTimer;

    // Handle Ctrl+K shortcut
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
            e.preventDefault();
            if (searchInput) {
                searchInput.focus();
            }
        }
    });

    if (searchInput && searchDropdown && searchResults) {
        // Hide dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!searchInput.contains(e.target) && !searchDropdown.contains(e.target)) {
                searchDropdown.classList.add('hidden');
            }
        });

        searchInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            const query = this.value.trim();
            
            if (query.length === 0) {
                searchDropdown.classList.add('hidden');
                return;
            }

            debounceTimer = setTimeout(() => {
                fetch('/ajax_search?q=' + encodeURIComponent(query), {
                    credentials: 'include',
                    headers: {
                        'Accept': 'application/json'
                    }
                })
                    .then(response => {
                        const contentType = response.headers.get('content-type');
                        if (contentType && contentType.indexOf('application/json') === -1) {
                            throw new Error('Not a JSON response. You might be logged out or redirected.');
                        }
                        return response.json();
                    })
                    .then(data => {
                        searchResults.innerHTML = '';
                        if (data.error === 'not_logged_in') {
                            searchResults.innerHTML = '<li class="px-4 py-4 text-center text-red-500 text-xs font-bold"><i class="fa-solid fa-triangle-exclamation mr-1"></i> Session expired or cookies blocked. Try logging out and back in.</li>';
                        } else if (data.results && data.results.length > 0) {
                            data.results.forEach(item => {
                                const li = document.createElement('li');
                                li.innerHTML = `
                                    <a href="${item.url}.php" class="flex items-center px-4 py-2.5 hover:bg-brand-bg/50 transition-colors group">
                                        <div class="w-8 h-8 rounded-lg bg-brand-bg flex items-center justify-center mr-3 group-hover:bg-brand-primary/10 group-hover:text-brand-primary text-brand-muted transition-colors">
                                            <i class="${item.icon}"></i>
                                        </div>
                                        <div class="flex-1 min-w-0">
                                            <div class="text-sm font-semibold truncate text-brand-text group-hover:text-brand-primary transition-colors">${item.title}</div>
                                            <div class="text-[10px] uppercase font-bold tracking-wider text-brand-muted">${item.type}</div>
                                        </div>
                                    </a>
                                `;
                                searchResults.appendChild(li);
                            });
                        } else {
                            searchResults.innerHTML = '<li class="px-4 py-4 text-center text-brand-muted text-xs">No results found</li>';
                        }
                        searchDropdown.classList.remove('hidden');
                    })
                    .catch(err => {
                        console.error('Search error:', err);
                        searchResults.innerHTML = `<li class="px-4 py-4 text-center text-red-500 text-xs font-bold">Error: ${err.message}</li>`;
                        searchDropdown.classList.remove('hidden');
                    });
            }, 300); // 300ms debounce
        });
    }
});
</script>
<?php if (defined('SHOW_TELEGRAM_ICON') && SHOW_TELEGRAM_ICON === '1' && defined('TELEGRAM_LINK') && !empty(TELEGRAM_LINK)): ?>
<!-- Floating Telegram Icon -->
<a href="<?php echo htmlspecialchars(TELEGRAM_LINK); ?>" target="_blank" class="fixed bottom-6 right-6 z-[90] w-14 h-14 rounded-full flex items-center justify-center shadow-lg hover:scale-110 transition-all duration-300" style="background: linear-gradient(135deg, #42a5f5 0%, #1e88e5 100%); box-shadow: 0 4px 14px rgba(30,136,229,0.5);" aria-label="Join our Telegram">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 240" class="w-14 h-14">
        <path fill="#ffffff" d="M170.8 70.9c1.3-8.2-6.8-14.7-14.4-11.6L43.3 105.1c-5.6 2.3-5.5 10.3.1 12.4l28.4 11 11 35.5c1.4 4.5 6.9 6.1 10.5 3l17.7-15.6 27.9 20.5c4.7 3.5 11.4.9 12.6-4.8l19.3-96.2zM88.5 138.6l-6.9-22.3 65.5-40.7c1.7-1.1 3.3 1.1 1.9 2.4l-53.9 48.6c-2.7 2.4-4.4 5.7-4.9 9.3l-1.7 2.7z"/>
    </svg>
</a>
<?php endif; ?>

    <!-- Preline UI Script -->
    <script src="https://cdn.jsdelivr.net/npm/preline/dist/preline.min.js"></script>
</body>
</html>