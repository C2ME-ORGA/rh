<script data-c2me-scroll-regions>
    (() => {
        const selectors = {
            tableContainer: '.fi-ta-content-ctn',
        };

        let scheduled = false;

        const labelFor = (container) => {
            const table = container.querySelector('table');
            const tableLabel = table?.getAttribute('aria-label')?.trim();

            return tableLabel
                ? `Tableau ${tableLabel} — défilement horizontal`
                : 'Tableau de données — défilement horizontal';
        };

        const enhanceTableScrollRegions = () => {
            document.querySelectorAll(selectors.tableContainer).forEach((container) => {
                if (!(container instanceof HTMLElement)) {
                    return;
                }

                const isScrollable = container.scrollWidth > container.clientWidth + 1;

                if (isScrollable) {
                    if (!container.hasAttribute('tabindex')) {
                        container.setAttribute('tabindex', '0');
                        container.dataset.c2meScrollRegion = 'true';
                    }

                    if (!container.hasAttribute('role')) {
                        container.setAttribute('role', 'region');
                    }

                    if (!container.hasAttribute('aria-label')) {
                        container.setAttribute('aria-label', labelFor(container));
                    }

                    return;
                }

                if (container.dataset.c2meScrollRegion === 'true') {
                    container.removeAttribute('tabindex');
                    container.removeAttribute('role');
                    container.removeAttribute('aria-label');
                    delete container.dataset.c2meScrollRegion;
                }
            });
        };

        const scheduleEnhancement = () => {
            if (scheduled) {
                return;
            }

            scheduled = true;
            window.requestAnimationFrame(() => {
                scheduled = false;
                enhanceTableScrollRegions();
            });
        };

        enhanceTableScrollRegions();

        document.addEventListener('livewire:navigated', scheduleEnhancement);
        window.addEventListener('resize', scheduleEnhancement, { passive: true });

        if (document.body) {
            new MutationObserver(scheduleEnhancement).observe(document.body, {
                childList: true,
                subtree: true,
            });
        }
    })();
</script>
