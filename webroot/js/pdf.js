// A single page at a time keeps large drawings usable on small screens.
(async () => {
    const reader = document.querySelector('.pdf-reader, .document-thumbnail');
    if (!reader) return;
    const find = name => reader.querySelector('[data-' + name + ']');
    const pane = reader.querySelector('.pdf-window');
    const canvas = reader.querySelector('canvas');
    const notice = find('notice');
    const input = find('page');
    const fail = () => {
        canvas.hidden = true;
        if (!pane) {
            notice.parentElement.remove();
            return;
        }
        notice.textContent = reader.dataset.error;
        notice.hidden = false;
    };

    try {
        const response = await fetch(reader.dataset.pdf, {
            mode: 'same-origin', redirect: 'error', cache: 'no-store',
            headers: {'X-CDE-Preview': pane ? 'pdf' : 'thumbnail'},
        });
        const type = response.headers.get('Content-Type');
        if (response.ok && !pane && type?.startsWith('image/png')) {
            const image = await createImageBitmap(await response.blob());
            canvas.width = image.width;
            canvas.height = image.height;
            canvas.getContext('2d').drawImage(image, 0, 0);
            image.close();
            notice.hidden = true;
            canvas.hidden = false;
            return;
        }
        if (!response.ok || !type?.startsWith('application/octet-stream')) {
            throw new Error('Download unavailable');
        }
        // Full reader, or a card on a server without Poppler.
        const pdf = await import(reader.dataset.module);
        pdf.GlobalWorkerOptions.workerSrc = reader.dataset.worker;
        const open = data => pdf.getDocument({
            data: new Uint8Array(data),
            isEvalSupported: false,
        });
        const file = await open(await response.arrayBuffer()).promise;
        if (!pane) {
            try {
                const page = await file.getPage(1);
                const base = page.getViewport({scale: 1});
                const viewport = page.getViewport({scale: Math.min(480 / base.width, 320 / base.height)});
                canvas.width = Math.ceil(viewport.width);
                canvas.height = Math.ceil(viewport.height);
                await page.render({canvasContext: canvas.getContext('2d'), viewport}).promise;
                notice.hidden = true;
                canvas.hidden = false;
            } finally {
                await file.destroy();
            }
            return;
        }
        let number = 1;
        let zoom = 1;
        let fitPage = false;
        let minZoom = 0.5;
        let displayedPage;
        let sequence = 0;
        let task;
        let lastWidth = pane.clientWidth;
        let lastHeight = pane.offsetHeight;
        const padding = parseFloat(getComputedStyle(pane).paddingLeft);
        const loading = notice.textContent;
        input.max = file.numPages;
        const compare = find('compare');
        if (compare) {
            compare.disabled = false;
            compare.onclick = async () => {
                compare.disabled = true;
                try {
                    const module = await import(compare.dataset.src);
                    module.compare(reader.nextElementSibling, file, number, open);
                } catch {
                    notice.textContent = reader.dataset.error;
                    notice.hidden = false;
                } finally {
                    compare.disabled = false;
                }
            };
        }
        find('pages').textContent = file.numPages;
        input.disabled = find('fit').disabled = find('fit-page').disabled = false;

        const sheet = canvas.reviewNotes?.sheet(async anchor => {
            if (number !== anchor.page && anchor.page <= file.numPages) {
                number = anchor.page;
                await render();
            }
        });

        function layout(view, pointer) {
            const before = canvas.getBoundingClientRect();
            const bounds = pane.getBoundingClientRect();
            const focusX = () => pointer?.clientX ?? bounds.left + pane.clientWidth / 2;
            const focusY = () => pointer?.clientY ?? bounds.top + pane.clientHeight / 2;
            const x = focusX() - before.left;
            const y = focusY() - before.top;
            canvas.style.width = view.width + 'px';
            canvas.style.height = view.height + 'px';
            if (!before.width || !before.height || fitPage) {
                pane.scrollTo(0, 0);
                return;
            }
            // Both the page margins and the visible centre can change when scrollbars appear.
            const after = canvas.getBoundingClientRect();
            pane.scrollBy(
                after.left + x * after.width / before.width - focusX(),
                after.top + y * after.height / before.height - focusY(),
            );
        }

        async function render(pointer) {
            const ticket = ++sequence;
            task?.cancel();
            input.value = number;
            find('prev').disabled = number === 1;
            find('next').disabled = number === file.numPages;
            if (number !== displayedPage) {
                sheet?.page(0);
                notice.textContent = loading;
                notice.hidden = false;
                canvas.hidden = true;
            }
            try {
                const page = await file.getPage(number);
                if (ticket !== sequence) return;
                const base = page.getViewport({scale: 1});
                const widthScale = Math.max(1, pane.clientWidth - 2 * padding) / base.width;
                // offsetHeight includes the space freed when the horizontal scrollbar disappears.
                const heightScale = Math.max(1, pane.offsetHeight - 2 * padding) / base.height;
                const pageZoom = Math.min(1, heightScale / widthScale);
                minZoom = Math.min(0.5, pageZoom);
                zoom = fitPage ? pageZoom : Math.max(minZoom, zoom);
                find('in').disabled = zoom >= 8;
                find('out').disabled = zoom <= minZoom;
                find('scale').textContent = Math.round(100 * zoom) + '%';
                const view = page.getViewport({scale: widthScale * zoom});
                layout(view, pointer);
                // Scale the previous image immediately, then repaint once a wheel burst settles.
                if (pointer) {
                    await new Promise(resolve => setTimeout(resolve, 100));
                    if (ticket !== sequence) return;
                }
                const ratio = Math.min(window.devicePixelRatio || 1, 8192 / Math.max(view.width, view.height),
                    Math.sqrt(12000000 / (view.width * view.height)));
                const buffer = document.createElement('canvas');
                buffer.width = Math.ceil(view.width * ratio);
                buffer.height = Math.ceil(view.height * ratio);
                task = page.render({
                    canvasContext: buffer.getContext('2d'),
                    viewport: view,
                    transform: [ratio, 0, 0, ratio, 0, 0],
                });
                await task.promise;
                if (ticket !== sequence) return;
                canvas.width = buffer.width;
                canvas.height = buffer.height;
                canvas.getContext('2d').drawImage(buffer, 0, 0);
                buffer.width = 0;
                displayedPage = number;
                canvas.hidden = false;
                notice.hidden = true;
                sheet?.page(number);
                page.cleanup();
            } catch {
                if (ticket === sequence) {
                    sheet?.page(0);
                    fail();
                }
            }
        }

        function go(value) {
            number = Math.max(1, Math.min(file.numPages, Math.trunc(value) || number));
            render();
        }
        function resize(value, pointer) {
            const next = Math.max(minZoom, Math.min(8, value));
            if (next === zoom && !fitPage) return;
            fitPage = false;
            zoom = next;
            render(pointer);
        }
        function step(increase, pointer) {
            resize(increase ? zoom * 1.25 : zoom / 1.25, pointer);
        }
        find('prev').onclick = () => go(number - 1);
        find('next').onclick = () => go(number + 1);
        input.onchange = () => go(input.valueAsNumber);
        input.onkeydown = event => {
            if (event.key === 'Enter') input.blur();
        };
        find('in').onclick = () => step(true);
        find('out').onclick = () => step(false);
        find('fit').onclick = () => resize(1);
        find('fit-page').onclick = () => {
            fitPage = true;
            render();
        };
        document.addEventListener('keydown', event => {
            if (!event.ctrlKey || event.altKey || event.defaultPrevented || event.target.closest('.pdf-compare')) return;
            const plus = event.key === '+' || event.key === '=';
            if (!plus && event.key !== '-') return;
            event.preventDefault();
            step(plus);
        });
        reader.addEventListener('wheel', event => {
            if (!event.ctrlKey || !event.deltaY) return;
            event.preventDefault();
            step(event.deltaY < 0, pane.contains(event.target) ? event : null);
        }, {passive: false});
        new ResizeObserver(() => {
            if (lastWidth !== pane.clientWidth || (fitPage && lastHeight !== pane.offsetHeight)) {
                lastWidth = pane.clientWidth;
                lastHeight = pane.offsetHeight;
                render();
            }
        }).observe(pane);
        await render();
    } catch {
        fail();
    }
})();
