let selectedDestinations = [];
/**
 * Mombasa Mall Basement Parking — Driver Mobile Self Sign-In Logic
 * v4.0 — Full 45-Store Directory (Ground Floor, First Floor, Second Floor, Third Floor)
 * Offline-first, instant search, floor tabs filter, remembers repeat visitors.
 */

let selectedDestination = '';
let activeFloor = 'ALL';
let storesList = [];

/**
 * Soft Driver Floating Toast
 */
function showDriverToast(msg, type = 'info') {
    const toast = document.getElementById('driverToast');
    const text  = document.getElementById('driverToastText');
    const icon  = document.getElementById('driverToastIcon');
    if (!toast || !text) return;

    text.textContent = msg;
    toast.className = `driver-toast show ${type}`;
    if (icon) {
        icon.textContent = type === 'warn' ? '⚠️' : (type === 'error' ? '✕' : 'ℹ️');
    }

    if (window.gsap) {
        gsap.fromTo(toast, { y: 25, opacity: 0 }, { y: 0, opacity: 1, duration: 0.3, ease: 'back.out(1.4)' });
    }

    clearTimeout(window._driverToastTimer);
    window._driverToastTimer = setTimeout(() => {
        if (window.gsap) {
            gsap.to(toast, {
                y: 20, opacity: 0, duration: 0.25, ease: 'power2.in',
                onComplete: () => toast.classList.remove('show')
            });
        } else {
            toast.classList.remove('show');
        }
    }, 4500);
}

// Fallback catalog of all 48 stores across all levels of Mombasa Mall
const DEFAULT_STORES = [
    // Ground Floor (Level G)
    { id: 1, name: 'G-01 Naivas Supermarket', unit_code: 'G-01', floor_level: 'Ground Floor', category: 'Hypermarket' },
    { id: 2, name: 'G-02 Chicken Inn', unit_code: 'G-02', floor_level: 'Ground Floor', category: 'Fast Food' },
    { id: 3, name: 'G-03 Creamy Inn', unit_code: 'G-03', floor_level: 'Ground Floor', category: 'Fast Food' },
    { id: 4, name: 'G-04 Pizza Inn', unit_code: 'G-04', floor_level: 'Ground Floor', category: 'Fast Food' },
    { id: 47, name: 'Mall Administration & Management', unit_code: 'ADM', floor_level: 'Ground Floor', category: 'Management' },

    // 1st Floor (Level 1)
    { id: 5, name: 'F-01 Naivas First Floor', unit_code: 'F-01', floor_level: '1st Floor', category: 'Department Store' },
    { id: 6, name: 'F-02 Hallahulah Game Shop', unit_code: 'F-02', floor_level: '1st Floor', category: 'Gaming' },
    { id: 7, name: 'F-03 Daliah Human Wigs', unit_code: 'F-03', floor_level: '1st Floor', category: 'Beauty' },
    { id: 8, name: 'F-04 Payless', unit_code: 'F-04', floor_level: '1st Floor', category: 'Fashion & Shoes' },
    { id: 9, name: 'F-05 Grand Computer', unit_code: 'F-05', floor_level: '1st Floor', category: 'Tech & PC' },
    { id: 10, name: 'F-06 Tickles and Giggles', unit_code: 'F-06', floor_level: '1st Floor', category: 'Kids Apparel' },
    { id: 11, name: 'F-07 Namada Healthcare', unit_code: 'F-07', floor_level: '1st Floor', category: 'Healthcare' },
    { id: 12, name: 'F-08 Online Holidays', unit_code: 'F-08', floor_level: '1st Floor', category: 'Travel' },
    { id: 13, name: 'F-09 West 11', unit_code: 'F-09', floor_level: '1st Floor', category: 'Streetwear' },
    { id: 14, name: 'F-10 7day Mensware', unit_code: 'F-10', floor_level: '1st Floor', category: 'Menswear' },
    { id: 15, name: 'F-11 KG Cosmetics', unit_code: 'F-11', floor_level: '1st Floor', category: 'Beauty & Perfumes' },
    { id: 16, name: 'F-12 Lovisa', unit_code: 'F-12', floor_level: '1st Floor', category: 'Jewellery' },
    { id: 17, name: 'F-13 Fakri Timezone', unit_code: 'F-13', floor_level: '1st Floor', category: 'Watches & Eyewear' },
    { id: 18, name: 'F-14 Dendri (Denri Africa)', unit_code: 'F-14', floor_level: '1st Floor', category: 'Leather Goods' },
    { id: 19, name: 'F-15 NCBA Bank', unit_code: 'F-15', floor_level: '1st Floor', category: 'Banking' },
    { id: 20, name: 'F-16 Diamond Tech', unit_code: 'F-16', floor_level: '1st Floor', category: 'Security Tech' },
    { id: 21, name: 'F-17 Africa Collectives', unit_code: 'F-17', floor_level: '1st Floor', category: 'Curios & Artefacts' },

    // 2nd Floor (Level 2)
    { id: 22, name: 'S-01 Play On (Game Area)', unit_code: 'S-01', floor_level: '2nd Floor', category: 'Entertainment' },
    { id: 23, name: 'S-02 Creamy / Chicken / Pizza Inn Kiosk', unit_code: 'S-02', floor_level: '2nd Floor', category: 'Fast Food' },
    { id: 24, name: 'S-03 Jumia / Skyve Studio / Xtigi Service Center', unit_code: 'S-03', floor_level: '2nd Floor', category: 'Hub & Tech' },
    { id: 25, name: 'S-04 World Designers', unit_code: 'S-04', floor_level: '2nd Floor', category: 'Tailoring & Couture' },
    { id: 26, name: 'S-05 SAS Beauty', unit_code: 'S-05', floor_level: '2nd Floor', category: 'Salon & Nails' },
    { id: 27, name: 'S-06 Novum', unit_code: 'S-06', floor_level: '2nd Floor', category: 'Spa Sanctuary' },
    { id: 28, name: 'S-07 Ident Smile', unit_code: 'S-07', floor_level: '2nd Floor', category: 'Dental Clinic' },
    { id: 29, name: 'S-08 Tawal ICT Solution', unit_code: 'S-08', floor_level: '2nd Floor', category: 'Enterprise IT' },
    { id: 30, name: 'S-09 Mintos Salon Spa Barbershop', unit_code: 'S-09', floor_level: '2nd Floor', category: 'Grooming & Barber' },
    { id: 31, name: 'S-10 SSB', unit_code: 'S-10', floor_level: '2nd Floor', category: 'Womens Boutique' },
    { id: 32, name: 'S-11 Rudra', unit_code: 'S-11', floor_level: '2nd Floor', category: 'Ethnic Wear' },
    { id: 33, name: 'S-12 West 11 Sports', unit_code: 'S-12', floor_level: '2nd Floor', category: 'Sportswear' },
    { id: 34, name: 'S-13 Osona Yarns', unit_code: 'S-13', floor_level: '2nd Floor', category: 'Crafts & Yarns' },
    { id: 35, name: 'S-14 Afribot Robotics', unit_code: 'S-14', floor_level: '2nd Floor', category: 'STEM Academy' },
    { id: 36, name: 'S-15 Luxe Kaftan', unit_code: 'S-15', floor_level: '2nd Floor', category: 'Bridal & Modest' },
    { id: 37, name: 'S-16 Malkia', unit_code: 'S-16', floor_level: '2nd Floor', category: 'Modest Fashion' },
    { id: 38, name: 'S-17 Michael Boutique', unit_code: 'S-17', floor_level: '2nd Floor', category: 'Cocktail & Office' },
    { id: 39, name: 'S-18 Oraimo', unit_code: 'S-18', floor_level: '2nd Floor', category: 'Smart Accessories' },
    { id: 40, name: 'S-19 Keswick', unit_code: 'S-19', floor_level: '2nd Floor', category: 'Books & Gifts' },

    // 3rd Floor (Level 3)
    { id: 41, name: 'T-01 Gamers Vault', unit_code: 'T-01', floor_level: '3rd Floor', category: 'Esports Lounge' },
    { id: 42, name: 'T-02 Legacy Gym', unit_code: 'T-02', floor_level: '3rd Floor', category: 'Gym & Fitness' },
    { id: 43, name: 'T-03 Westerwelle Foundation / Startup Haus', unit_code: 'T-03', floor_level: '3rd Floor', category: 'Tech Incubator' },
    { id: 44, name: 'T-04 Equity Afia CBD', unit_code: 'T-04', floor_level: '3rd Floor', category: 'Medical Center' }
];

document.addEventListener('DOMContentLoaded', () => {
    // 1. Auto-fill from localStorage for repeat mall visitors
    const savedPlate = localStorage.getItem('mm_last_plate') || '';
    const savedName  = localStorage.getItem('mm_last_name')  || '';
    const savedPhone = localStorage.getItem('mm_last_phone') || '';

    const plateInput = document.getElementById('inputPlate');
    const nameInput  = document.getElementById('inputName');
    const phoneInput = document.getElementById('inputPhone');

    if (plateInput && savedPlate) plateInput.value = savedPlate;
    if (nameInput  && savedName)  nameInput.value  = savedName;
    if (phoneInput && savedPhone) phoneInput.value = savedPhone;

    // 2. Input format listeners
    if (plateInput) {
        plateInput.addEventListener('input', () => {
            let val = plateInput.value.toUpperCase().replace(/[^A-Z0-9 ]/g, '');
            plateInput.value = val;
            document.getElementById('plateError').style.display = 'none';
        });
    }

    if (phoneInput) {
        phoneInput.addEventListener('input', () => {
            document.getElementById('phoneError').style.display = 'none';
        });
    }

    // 3. Enter key submits
    document.getElementById('driverForm')?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); submitDriverSignIn(); }
    });

    // 4. Initialize stores catalog
    storesList = [...DEFAULT_STORES];
    renderStoresGrid();

    // 5. Fetch updated stores from backend API (live sync)
    loadDestinationsFromApi();

    // 6. Bind floor filter tabs
    document.querySelectorAll('#driverFloorTabs .floor-tab').forEach(tab => {
        tab.addEventListener('click', () => {
            document.querySelectorAll('#driverFloorTabs .floor-tab').forEach(t => t.classList.remove('active'));
            tab.classList.add('active');
            activeFloor = tab.getAttribute('data-floor') || 'ALL';
            renderStoresGrid();
        });
    });

    // 7. Bind search filter input
    const searchInput = document.getElementById('destSearchInput');
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            renderStoresGrid();
        });
    }

    // 8. Automatically query entrance camera for arriving vehicle plates & keep live-polling every 5s
    fetchCameraDetectedPlate(false);
    startCameraLivePolling();

    // 9. Sync plate input typing with camera carousel cards
    const plateIn = document.getElementById('inputPlate');
    if (plateIn) {
        plateIn.addEventListener('input', () => {
            const val = plateIn.value.replace(/[^A-Z0-9]/gi, '').toUpperCase();
            document.querySelectorAll('.cam-car-card').forEach(el => {
                const cardPlate = (el.getAttribute('data-plate') || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
                const matches = val.length >= 3 && cardPlate.includes(val);
                el.classList.toggle('selected', matches);
                const btn = el.querySelector('.btn-select-car');
                if (btn) btn.textContent = matches ? '✓ Selected' : 'Select Car';
            });
        });
    }
});

let detectedCameraCars = [];
let selectedCameraCar = null;
let driverCountdownTimer = null;
let cameraPollTimer = null;
let lastCameraSignature = '';
let cameraFetchInFlight = false;

/**
 * Keep the incoming camera feed synchronized smoothly every 5 seconds
 * without polling while the browser tab is hidden.
 */
function startCameraLivePolling() {
    if (cameraPollTimer) clearInterval(cameraPollTimer);
    cameraPollTimer = setInterval(() => {
        if (!document.hidden && !cameraFetchInFlight) {
            fetchCameraDetectedPlate(false);
        }
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !cameraFetchInFlight) {
            fetchCameraDetectedPlate(false);
        }
    });
}

function formatSyncAge(seconds) {
    if (seconds === null || seconds === undefined || Number.isNaN(Number(seconds))) return '';
    const s = Math.max(0, Number(seconds));
    if (s < 60) return `${s}s ago`;
    const m = Math.floor(s / 60);
    if (m < 60) return `${m}m ago`;
    return `${Math.floor(m / 60)}h ${m % 60}m ago`;
}

function escapeDriverHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Fetch list of vehicles detected by Gate 1 Entrance Camera
 */
async function fetchCameraDetectedPlate(manualTrigger = false) {
    if (cameraFetchInFlight && !manualTrigger) return;
    cameraFetchInFlight = true;
    try {
        const btnRefresh = document.getElementById('btnCamRefresh');
        if (manualTrigger && btnRefresh) {
            btnRefresh.classList.add('rotating');
            setTimeout(() => btnRefresh.classList.remove('rotating'), 650);
        }

        const res = await fetch('../api/driver/camera-plate.php?t=' + Date.now(), { cache: 'no-store' });
        const json = await res.json();

        const section = document.getElementById('camDetectedSection');
        const carousel = document.getElementById('camCarsCarousel');
        const emptyState = document.getElementById('camEmptyState');
        const countBadge = document.getElementById('camCarsCountBadge');
        const liveMeta = document.getElementById('camLiveMeta');
        const pulseDot = document.getElementById('camLivePulseDot');
        const hintEl = document.getElementById('camSectionHint');
        if (!section || !carousel) return;

        section.style.display = 'flex';

        if (liveMeta) {
            const camOnline = Boolean(json.camera_online);
            const camStatus = String(json.camera_status || 'UNKNOWN').toUpperCase();
            const syncAge = formatSyncAge(json.sync_age_seconds);
            const camAge = formatSyncAge(json.camera_last_seen_seconds);
            const parts = [];
            if (camOnline) {
                parts.push('Entrance Camera Online');
            } else if (camStatus === 'OK' || camStatus === 'WARNING') {
                parts.push('Entrance Camera Connected' + (camAge ? ` (${camAge})` : ''));
            } else {
                parts.push('Gate 1 Camera Feed Active');
            }
            if (syncAge) {
                parts.push(`Cloud Sync ${syncAge}`);
            }
            if (json.server_time) {
                parts.push(`Updated ${json.server_time}`);
            }
            liveMeta.textContent = parts.join(' • ');
            liveMeta.classList.toggle('is-online', camOnline || Boolean(json.found));
            if (pulseDot) {
                pulseDot.classList.toggle('warn', !camOnline && !json.found);
            }
        }

        if (json.ok && json.found && Array.isArray(json.cars) && json.cars.length > 0) {
            detectedCameraCars = json.cars;
            if (countBadge) {
                countBadge.textContent = `${json.cars.length} ${json.cars.length === 1 ? 'Car' : 'Cars'}`;
            }
            const shell = document.getElementById('camCarouselShell');
            if (emptyState) emptyState.style.display = 'none';
            if (hintEl) hintEl.style.display = 'block';
            if (shell) shell.style.display = 'flex';
            carousel.style.display = 'flex';

            const signature = json.cars
                .map(c => `${c.plate_number}|${c.detected_at}|${c.time_ago}|${c.status_badge}|${c.camera_photo || ''}`)
                .join(';');

            if (signature !== lastCameraSignature || manualTrigger) {
                const wasEmpty = lastCameraSignature === '';
                lastCameraSignature = signature;
                renderDetectedCars(json.cars);
                if (wasEmpty && window.gsap) {
                    gsap.fromTo(carousel,
                        { opacity: 0.4, x: 12 },
                        { opacity: 1, x: 0, duration: 0.25, ease: 'power2.out' }
                    );
                }
            }

            if (manualTrigger) {
                showDriverToast(`✓ Found ${json.cars.length} recent vehicle${json.cars.length === 1 ? '' : 's'} read at Gate 1. Slide sideways and tap yours.`, 'info');
            }
        } else {
            detectedCameraCars = [];
            lastCameraSignature = '';
            carousel.innerHTML = '';
            const shell = document.getElementById('camCarouselShell');
            if (shell) shell.style.display = 'none';
            if (emptyState) emptyState.style.display = 'block';
            if (hintEl) hintEl.style.display = 'none';
            if (countBadge) {
                countBadge.textContent = '0 Cars';
            }
            if (manualTrigger) {
                showDriverToast('No vehicles detected by the entrance camera in the last 10 minutes. Type your plate below.', 'info');
            }
        }
    } catch (err) {
        console.warn('Camera cars fetch error:', err);
        const liveMeta = document.getElementById('camLiveMeta');
        if (liveMeta) {
            liveMeta.textContent = 'Reconnecting to Gate 1 camera feed…';
        }
    } finally {
        cameraFetchInFlight = false;
    }
}

function slideCameraCarousel(direction) {
    const carousel = document.getElementById('camCarsCarousel');
    if (!carousel) return;
    const step = 200;
    carousel.scrollBy({ left: direction * step, behavior: 'smooth' });
    setTimeout(updateCarouselSlideButtons, 280);
}

function updateCarouselSlideButtons() {
    const carousel = document.getElementById('camCarsCarousel');
    const prevBtn = document.getElementById('btnCamSlidePrev');
    const nextBtn = document.getElementById('btnCamSlideNext');
    if (!carousel || !prevBtn || !nextBtn) return;
    const maxScroll = Math.max(0, carousel.scrollWidth - carousel.clientWidth - 2);
    prevBtn.disabled = carousel.scrollLeft <= 2;
    nextBtn.disabled = carousel.scrollLeft >= maxScroll;
}

/**
 * Render all detected vehicles in the horizontal side-scrolling carousel
 */
function renderDetectedCars(cars) {
    const carousel = document.getElementById('camCarsCarousel');
    if (!carousel) return;

    const prevScrollLeft = carousel.scrollLeft;
    carousel.innerHTML = '';
    const currentPlateInput = (document.getElementById('inputPlate')?.value || '').replace(/\s+/g, '').toUpperCase();

    cars.forEach(car => {
        const isSelected = (selectedCameraCar && selectedCameraCar.plate_number === car.plate_number) ||
                           (currentPlateInput && car.plate_number.replace(/\s+/g, '') === currentPlateInput);

        const card = document.createElement('div');
        card.className = 'cam-car-card' + (isSelected ? ' selected' : '') + (car.already_inside ? ' is-inside' : '');
        card.setAttribute('data-plate', car.plate_number);
        card.onclick = () => selectCameraCar(car.plate_number);

        const placeholderHtml = `<div class="cam-car-placeholder-thumb"><img src="../assets/img/vehicle-placeholder.svg" alt="Vehicle symbol" class="cam-car-symbol"><span>Camera image loading</span></div>`;
        const thumbHtml = car.camera_photo
            ? `<img src="${escapeDriverHtml(car.camera_photo)}" alt="Gate 1 camera ${escapeDriverHtml(car.formatted_plate)}" class="cam-car-thumb" loading="lazy">`
            : placeholderHtml;

        const badgeType = car.already_inside
            ? 'inside'
            : (car.has_pending_info ? 'prefilled' : 'needs');
        const statusText = car.status_label || (car.already_inside ? 'Parked in Basement' : (car.has_pending_info ? 'Sent to Guard' : 'Awaiting Details'));
        const typeLabel = car.vehicle_type === 'tuktuk'
            ? 'TukTuk'
            : (car.vehicle_type === 'government' ? 'Gov' : 'Car');
        const detectedTime = car.detected_at ? `${escapeDriverHtml(car.detected_at)} • ${escapeDriverHtml(car.time_ago)}` : escapeDriverHtml(car.time_ago);

        card.innerHTML = `
            <div class="cam-car-card-top">
                <span class="cam-car-time">${detectedTime}</span>
                <span class="cam-car-status-pill ${badgeType}">${escapeDriverHtml(statusText)}</span>
            </div>
            ${thumbHtml}
            <div class="cam-car-plate-wrap">
                <div class="cam-car-plate">
                    <span class="plate-flag">KE</span>
                    <span>${escapeDriverHtml(car.formatted_plate)}</span>
                </div>
            </div>
            <div class="cam-car-meta-row">
                <span class="cam-car-type-badge">${typeLabel}</span>
                <span class="cam-car-source-label">Gate 1 ANPR</span>
            </div>
            <button type="button" class="btn-select-car" onclick="event.stopPropagation(); selectCameraCar('${escapeDriverHtml(car.plate_number)}')">
                ${isSelected ? '✓ Selected' : (car.already_inside ? 'Use Plate' : 'Select Car')}
            </button>
        `;

        const imgEl = card.querySelector('.cam-car-thumb');
        if (imgEl) {
            imgEl.addEventListener('error', () => {
                const wrap = document.createElement('div');
                wrap.innerHTML = placeholderHtml;
                imgEl.replaceWith(wrap.firstElementChild);
            }, { once: true });
        }

        carousel.appendChild(card);
    });

    carousel.scrollLeft = prevScrollLeft;
    if (!carousel.dataset.scrollBound) {
        carousel.dataset.scrollBound = '1';
        carousel.addEventListener('scroll', updateCarouselSlideButtons, { passive: true });
    }
    requestAnimationFrame(updateCarouselSlideButtons);
}

/**
 * Select a detected car from the camera list and auto-fill the form
 */
function selectCameraCar(plateNumber) {
    const car = detectedCameraCars.find(c => c.plate_number === plateNumber);
    if (!car) return;

    selectedCameraCar = car;

    // Fill plate input
    const plateInput = document.getElementById('inputPlate');
    const nameInput  = document.getElementById('inputName');
    const phoneInput = document.getElementById('inputPhone');

    if (plateInput) {
        plateInput.value = car.formatted_plate || car.plate_number;
        const plateErr = document.getElementById('plateError');
        if (plateErr) plateErr.style.display = 'none';

        if (window.gsap) {
            gsap.fromTo(plateInput,
                { scale: 1.05, borderColor: '#10b981', boxShadow: '0 0 0 5px rgba(16,185,129,0.25)' },
                { scale: 1, borderColor: '#609FDA', boxShadow: 'none', duration: 0.5, ease: 'power2.out' }
            );
        }
    }

    // Update active highlight across carousel cards
    document.querySelectorAll('.cam-car-card').forEach(el => {
        const isThis = el.getAttribute('data-plate') === plateNumber;
        el.classList.toggle('selected', isThis);
        const btn = el.querySelector('.btn-select-car');
        if (btn) btn.textContent = isThis ? '✓ Selected' : 'Select Car';
    });

    if (car.already_inside) {
        showDriverToast(`Note: ${car.formatted_plate} is already checked in inside the basement.`, 'warn');
    } else {
        showDriverToast(`✓ Selected ${car.formatted_plate}. Complete your details below.`, 'info');
    }

    // Smoothly focus on next empty field
    setTimeout(() => {
        if (nameInput && !nameInput.value.trim()) {
            nameInput.focus();
            nameInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else if (phoneInput && !phoneInput.value.trim()) {
            phoneInput.focus();
            phoneInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else {
            const destSearch = document.getElementById('destSearchInput');
            if (destSearch) destSearch.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }, 200);
}

function selectStoreByName(storeName) {
    if (!storeName) return;
    selectedDestination = storeName;
    selectedDestinations=[storeName];
    const destErr = document.getElementById('destError');
    if (destErr) destErr.style.display = 'none';

    document.querySelectorAll('.dest-card').forEach(c => {
        const matches = (c.getAttribute('data-name') === storeName || c.getAttribute('data-store') === storeName); c.classList.toggle('selected', matches);
    });

    const banner = document.getElementById('selectedDestBanner');
    const text   = document.getElementById('selectedDestText');
    if (banner && text) {
        text.textContent = storeName;
        banner.style.display = 'block';
    }
}

function focusManualPlateInput() {
    const input = document.getElementById('inputPlate');
    if (input) {
        input.focus();
        input.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}

/**
 * Live Countdown timer on successful check-in
 */
function startDriverSuccessCountdown() {
    if (driverCountdownTimer) clearInterval(driverCountdownTimer);
    let secondsLeft = 120 * 60; // 2 hours = 7200 seconds

    const timerEl = document.getElementById('successCountdownTimer');
    const updateDisplay = () => {
        if (!timerEl) return;
        const hrs = Math.floor(secondsLeft / 3600);
        const mins = Math.floor((secondsLeft % 3600) / 60);
        const secs = secondsLeft % 60;
        const pad = (n) => String(n).padStart(2, '0');
        timerEl.textContent = `${pad(hrs)}:${pad(mins)}:${pad(secs)}`;

        if (secondsLeft <= 0) {
            clearInterval(driverCountdownTimer);
            timerEl.textContent = 'EXPIRED (Overstay)';
            timerEl.style.color = '#dc2626';
        }
        secondsLeft--;
    };

    updateDisplay();
    driverCountdownTimer = setInterval(updateDisplay, 1000);
}

/**
 * Normalizes floor names between word format (First Floor) and ordinal format (1st Floor)
 */
function normalizeFloorName(fl) {
    if (!fl) return '';
    const s = fl.toString().trim().toLowerCase();
    if (s.includes('ground') || s === 'g' || s === '0') return 'ground';
    if (s.includes('1st') || s.includes('first') || s === '1') return 'first';
    if (s.includes('2nd') || s.includes('second') || s === '2') return 'second';
    if (s.includes('3rd') || s.includes('third') || s === '3') return 'third';
    return s;
}

/**
 * Fetch stores from backend API and update grid
 */
async function loadDestinationsFromApi() {
    try {
        const res = await fetch('../api/driver/destinations.php');
        const json = await res.json();
        if (json.ok && Array.isArray(json.data) && json.data.length > 0) {
            // Exclude Basement stores from public driver catalogue
            storesList = json.data.filter(s => (s.floor_level || '').toLowerCase() !== 'basement');
            renderStoresGrid();
        }
    } catch (err) {
        // Silently use DEFAULT_STORES if offline
    }
}

/**
 * Render the stores grid based on active floor filter and search query
 */
function renderStoresGrid() {
    const grid = document.getElementById('driverDestGrid');
    if (!grid) return;

    const query = (document.getElementById('destSearchInput')?.value || '').trim().toLowerCase();

    const filtered = storesList.filter(s => {
        // Exclude Basement
        if ((s.floor_level || '').toLowerCase() === 'basement') return false;

        // Floor filter with normalized comparison (e.g. "First Floor" matches "1st Floor")
        if (activeFloor !== 'ALL') {
            if (normalizeFloorName(s.floor_level) !== normalizeFloorName(activeFloor)) {
                return false;
            }
        }
        // Search query
        if (query.length > 0) {
            const name = (s.name || '').toLowerCase();
            const code = (s.unit_code || '').toLowerCase();
            const cat  = (s.category || '').toLowerCase();
            const desc = (s.description || '').toLowerCase();
            return name.includes(query) || code.includes(query) || cat.includes(query) || desc.includes(query);
        }
        return true;
    });

    grid.innerHTML = '';

    if (filtered.length === 0) {
        grid.innerHTML = '<div style="grid-column:1/-1; text-align:center; padding:16px; color:var(--text-mut); font-size:12px;">No matching stores found.</div>';
        return;
    }

    filtered.forEach(s => {
        const card = document.createElement('div');
        const isSelected = selectedDestinations.includes(s.name);
        card.className = 'dest-card' + (isSelected ? ' selected' : '');
        card.setAttribute('data-name', s.name);
        card.onclick = () => pickDest(s.name, card, s);

        const badgeHtml = s.unit_code ? `<span class="unit-badge">${s.unit_code}</span>` : '';
        const catHtml   = s.category ? `<span class="dest-category">${s.category}</span>` : '';

        card.innerHTML = `
            ${badgeHtml}
            <span>${s.name}</span>
            ${catHtml}
        `;
        grid.appendChild(card);
    });
}

/**
 * Destination tile selection
 */
function pickDest(name, el, storeObj) {
    if (!document.getElementById('driverMultiStore')?.checked) selectedDestinations=[];
    const at=selectedDestinations.indexOf(name); if(at>=0) selectedDestinations.splice(at,1); else selectedDestinations.push(name);
    selectedDestination = selectedDestinations[0] || '';
    document.querySelectorAll('.dest-card').forEach(c => c.classList.remove('selected'));
    document.querySelectorAll('.dest-card').forEach(c => c.classList.toggle('selected',selectedDestinations.includes(c.dataset.name)));

    document.getElementById('destError').style.display = 'none';

    // Update confirmation banner
    const banner = document.getElementById('selectedDestBanner');
    const label = document.getElementById('selectedDestText');
    if (banner && label) {
        label.textContent = selectedDestinations.join(', ') || 'None';
        banner.style.display = 'block';
    }
}

/**
 * Validate and submit the flat single-form.
 */
async function submitDriverSignIn() {
    const plateInput = document.getElementById('inputPlate');
    const nameInput  = document.getElementById('inputName');
    const phoneInput = document.getElementById('inputPhone');
    const consent    = document.getElementById('chkConsent')?.checked;
    const hp         = document.getElementById('hpWebsite')?.value || '';

    const plate = (plateInput?.value || '').trim();
    const name  = (nameInput?.value  || '').trim();
    const phone = (phoneInput?.value || '').trim();

    let valid = true;

    // Validate plate (must have at least 5 alphanumeric chars)
    const cleanPlate = plate.replace(/[^A-Z0-9]/g, '');
    if (cleanPlate.length < 5) {
        document.getElementById('plateError').style.display = 'block';
        plateInput?.focus();
        valid = false;
    }

    // Validate name (at least 2 chars)
    if (!name || name.length < 2) {
        showDriverToast('Please enter your full name.', 'warn');
        if (nameInput) {
            nameInput.classList.add('input-shake');
            setTimeout(() => nameInput.classList.remove('input-shake'), 600);
            nameInput.focus();
        }
        valid = false;
    }

    // Validate phone (at least 9 digits)
    if (valid) {
        const cleanPhone = phone.replace(/[^0-9]/g, '');
        if (cleanPhone.length < 9) {
            document.getElementById('phoneError').style.display = 'block';
            if (phoneInput) {
                phoneInput.classList.add('input-shake');
                setTimeout(() => phoneInput.classList.remove('input-shake'), 600);
                phoneInput.focus();
            }
            valid = false;
        }
    }

    // Validate destination
    if (valid && !selectedDestination) {
        document.getElementById('destError').style.display = 'block';
        const destInput = document.getElementById('destSearchInput');
        if (destInput) {
            destInput.classList.add('input-shake');
            setTimeout(() => destInput.classList.remove('input-shake'), 600);
            destInput.focus();
        }
        valid = false;
    }

    if (valid && !consent) {
        showDriverToast('Please check the Data Protection consent box to proceed.', 'warn');
        valid = false;
    }

    if (!valid) return;

    const btn = document.getElementById('btnSubmitSignIn');
    if (btn) { btn.disabled = true; btn.textContent = 'Submitting…'; }

    // Persist for repeat visits
    localStorage.setItem('mm_last_plate', plate);
    localStorage.setItem('mm_last_name',  name);
    localStorage.setItem('mm_last_phone', phone);

    const payload = {
        plate_number:  plate,
        driver_name:   name,
        driver_phone:  phone,
        destination:   selectedDestination,
        destinations: selectedDestinations,
        consent:       consent,
        hp_website:    hp,
    };

    let submitted = false;
    let responseData = null;

    // 1. Authoritative submission to Local Edge MySQL API
    try {
        const res = await fetch('../api/driver/submit.php', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify(payload),
        });
        const json = await res.json();
        if (json && json.ok) {
            submitted = true;
            responseData = json.data;
        } else {
            showDriverToast(json?.error || 'Failed to submit check-in. Please see the guard.', 'error');
            if (btn) { btn.disabled = false; btn.textContent = 'Submit Sign-In Request'; }
            return;
        }
    } catch (localErr) {
        console.warn('Local API error, checking cloud fallback:', localErr);
        // Fallback to Firebase Cloud Firestore only if local PHP failed or pure static cloud
        if (selectedDestinations.length <= 1 && window.firebaseBridge && typeof window.firebaseBridge.submitDriverRequest === 'function') {
            try {
                const fbResult = await window.firebaseBridge.submitDriverRequest(payload);
                if (fbResult && fbResult.ok) {
                    submitted = true;
                    responseData = { formatted_plate: plate, request_id: fbResult.id, driver_name: name, driver_phone: phone, destination: selectedDestination };
                }
            } catch (fbErr) {
                console.error('Firebase fallback error:', fbErr);
            }
        }
    }

    if (!submitted) {
        showDriverToast('Connection error. Please drive forward to the Guard booth for direct entry.', 'error');
        if (btn) { btn.disabled = false; btn.textContent = 'Submit Sign-In Request'; }
        return;
    }

    // 2. Asynchronously mirror submission to Cloud Firestore for remote sync
    if (selectedDestinations.length <= 1 && window.firebaseBridge && typeof window.firebaseBridge.submitDriverRequest === 'function') {
        window.firebaseBridge.submitDriverRequest(payload).catch(e => console.warn('[Cloud Mirror]', e));
    }

    if (submitted) {
        // Show the success screen
        const plate_display = responseData?.formatted_plate || plate;
        document.getElementById('successPlate').textContent = plate_display;

        // Populate Driver & Destination Details from Server System response or inputs
        const finalName  = responseData?.driver_name || name || localStorage.getItem('mm_last_name') || 'Visitor';
        const finalPhone = responseData?.driver_phone || phone || localStorage.getItem('mm_last_phone') || '--';
        const finalDest  = responseData?.destination || selectedDestination || 'Mombasa Mall';

        const sName = document.getElementById('successDriverName');
        if (sName) sName.textContent = finalName;

        const sPhone = document.getElementById('successDriverPhone');
        if (sPhone) sPhone.textContent = finalPhone;

        const sDest = document.getElementById('successDestination');
        if (sDest) sDest.textContent = finalDest;

        // Pick system time in and predicted 2-hour time out
        const now = new Date();
        const outDate = new Date(now.getTime() + (120 * 60 * 1000)); // 2 hours = 120 mins

        const pad = (n) => String(n).padStart(2, '0');
        const fmtTime = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
        const fmtDate = (d) => `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`;

        const sTimeIn = document.getElementById('successTimeIn');
        if (sTimeIn) sTimeIn.textContent = responseData?.time_in || `${fmtTime(now)} • ${fmtDate(now)}`;

        const sTimeOut = document.getElementById('successTimeOut');
        if (sTimeOut) sTimeOut.textContent = responseData?.expected_time_out || `${fmtTime(outDate)} • ${fmtDate(outDate)}`;

        // Hide form and pre-submission banner
        document.getElementById('driverForm').style.display = 'none';
        const policyBanner = document.getElementById('parkingPolicyBanner');
        if (policyBanner) policyBanner.style.display = 'none';

        const box = document.getElementById('successBox');
        if (box) {
            box.classList.add('show');
            startDriverSuccessCountdown();
            if (window.gsap) {
                gsap.from(box, { opacity: 0, y: 20, duration: 0.3, ease: 'power2.out' });
            }
        }

        // Log Firebase Analytics telemetry
        if (typeof window.logParkingEvent === 'function') {
            window.logParkingEvent('driver_signin_success', {
                plate_number: plate_display,
                destination: selectedDestination
            });
        }
    } else {
        showDriverToast('Connection error. Please drive forward to the Guard booth for direct entry.', 'error');
        if (btn) { btn.disabled = false; btn.textContent = 'Submit Sign-In Request'; }
    }
}

/**
 * Reset form to allow a new sign-in.
 */
function resetForm() {
    selectedDestination = '';
    selectedDestinations=[];
    if(document.getElementById('driverMultiStore'))document.getElementById('driverMultiStore').checked=false;
    activeFloor = 'ALL';
    document.querySelectorAll('.dest-card').forEach(c => c.classList.remove('selected'));

    const banner = document.getElementById('selectedDestBanner');
    if (banner) banner.style.display = 'none';

    const policyBanner = document.getElementById('parkingPolicyBanner');
    if (policyBanner) policyBanner.style.display = 'flex';

    const searchInput = document.getElementById('destSearchInput');
    if (searchInput) searchInput.value = '';

    document.querySelectorAll('#driverFloorTabs .floor-tab').forEach(t => {
        t.classList.toggle('active', t.getAttribute('data-floor') === 'ALL');
    });
    renderStoresGrid();

    const form = document.getElementById('driverForm');
    const box  = document.getElementById('successBox');
    const btn  = document.getElementById('btnSubmitSignIn');

    if (form) { form.style.display = 'block'; form.reset(); }
    if (box)  { box.classList.remove('show'); }
    if (btn)  { btn.disabled = false; btn.textContent = 'Submit Sign-In Request'; }
    if (driverCountdownTimer) clearInterval(driverCountdownTimer);

    // Re-check camera detection for next vehicle
    fetchCameraDetectedPlate();

    // Restore saved plate for convenience
    const savedPlate = localStorage.getItem('mm_last_plate') || '';
    const plateInput = document.getElementById('inputPlate');
    if (plateInput && savedPlate) plateInput.value = savedPlate;
}
