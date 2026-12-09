document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-listing-bookmark]').forEach((button) => {
        const label = button.querySelector('[data-bookmark-label]');
        const feedback = button.parentElement?.querySelector('[data-bookmark-feedback]');
        const icon = button.querySelector('i');
        if (!label || !feedback || !icon) {
            return;
        }

        button.addEventListener('click', async () => {
            if (button.disabled) {
                return;
            }

            button.disabled = true;
            feedback.hidden = true;
            try {
                const isBookmarked = button.dataset.bookmarked === 'true';
                const response = await fetch('listing-bookmark.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                    body: new URLSearchParams({
                        listing_id: button.dataset.listingId || '',
                        bookmark_action: isBookmarked ? 'remove' : 'save',
                        csrf_token: button.dataset.csrfToken || '',
                    }),
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'The bookmark could not be updated.');
                }

                button.dataset.bookmarked = String(result.bookmarked);
                button.setAttribute('aria-pressed', String(result.bookmarked));
                button.setAttribute(
                    'aria-label',
                    `${result.bookmarked ? 'Remove bookmark for' : 'Save'} ${button.dataset.listingTitle || 'home'}`
                );
                button.classList.toggle('is-bookmarked', result.bookmarked);
                icon.className = `${result.bookmarked ? 'fa-solid' : 'fa-regular'} fa-bookmark`;
                label.textContent = result.bookmarked ? 'Remove bookmark' : 'Save home';

                if (button.closest('.saved-home-card')) {
                    window.location.reload();
                }
            } catch (error) {
                feedback.textContent = error instanceof Error
                    ? error.message
                    : 'The bookmark could not be updated. Please try again.';
                feedback.hidden = false;
            } finally {
                button.disabled = false;
            }
        });
    });

    document.querySelectorAll('[data-signup-form]').forEach((form) => {
        const dialog = form.querySelector('[data-signup-terms-dialog]');
        const submitButton = form.querySelector('[data-signup-submit]');
        const confirmButton = form.querySelector('[data-signup-terms-confirm]');
        const cancelButton = form.querySelector('[data-signup-terms-cancel]');
        const consent = form.querySelector('#signupTermsAccepted');
        const fullName = form.querySelector('#fullName');
        const nameOutput = dialog?.querySelector('[data-signup-terms-name]');
        const title = dialog?.querySelector('#signupTermsTitle');

        if (
            !(dialog instanceof HTMLDialogElement)
            || !submitButton
            || !confirmButton
            || !cancelButton
            || !(consent instanceof HTMLInputElement)
            || !(fullName instanceof HTMLInputElement)
            || !nameOutput
            || !title
        ) {
            return;
        }

        const syncName = () => {
            nameOutput.textContent = fullName.value.trim() || 'your account';
        };

        form.addEventListener('submit', (event) => {
            if (dialog.open) {
                if (event.submitter === confirmButton && consent.checked) {
                    return;
                }
                if (event.submitter !== confirmButton) {
                    event.preventDefault();
                }
                return;
            }

            event.preventDefault();
            if (!form.reportValidity()) {
                return;
            }

            syncName();
            consent.disabled = false;
            consent.required = true;
            dialog.showModal();
            title.focus();
        });

        fullName.addEventListener('input', syncName);
        cancelButton.addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            consent.checked = false;
            consent.disabled = true;
            consent.required = false;
            submitButton.focus();
        });
    });

    document.querySelectorAll('[data-booking-checkout="active"]').forEach((form) => {
        const paymentPanel = form.querySelector('[data-checkout-panel="payment"]');
        const reviewPanel = form.querySelector('[data-checkout-panel="review"]');
        const nextButton = form.querySelector('[data-checkout-next]');
        const backButton = form.querySelector('[data-checkout-back]');
        const submitButton = form.querySelector('[data-checkout-submit]');
        const progressSteps = Array.from(form.querySelectorAll('[data-checkout-progress-step]'));
        const paymentMethodOutput = form.querySelector('[data-checkout-payment-label]');

        if (!paymentPanel || !reviewPanel || !nextButton || !backButton || !submitButton || progressSteps.length !== 2) {
            return;
        }

        const showStep = (step) => {
            const isReview = step === 'review';
            const selectedMethod = form.querySelector('input[name="booking_payment_method"]:checked');
            if (selectedMethod && paymentMethodOutput) {
                paymentMethodOutput.textContent = selectedMethod.dataset.paymentLabel;
            }

            paymentPanel.hidden = isReview;
            reviewPanel.hidden = !isReview;
            nextButton.hidden = isReview;
            backButton.hidden = !isReview;
            submitButton.hidden = !isReview;

            progressSteps.forEach((progressStep) => {
                const isCurrent = progressStep.dataset.checkoutProgressStep === step;
                const isComplete = step === 'review' && progressStep.dataset.checkoutProgressStep === 'payment';
                progressStep.classList.toggle('is-current', isCurrent);
                progressStep.classList.toggle('is-complete', isComplete);
                if (isCurrent) {
                    progressStep.setAttribute('aria-current', 'step');
                } else {
                    progressStep.removeAttribute('aria-current');
                }
            });
        };

        showStep('payment');
        nextButton.addEventListener('click', () => {
            if (form.reportValidity()) {
                showStep('review');
                reviewPanel.querySelector('h2')?.focus();
            }
        });
        backButton.addEventListener('click', () => {
            showStep('payment');
            paymentPanel.querySelector('h2')?.focus();
        });
        form.addEventListener('submit', (event) => {
            if (reviewPanel.hidden) {
                event.preventDefault();
                if (form.reportValidity()) {
                    showStep('review');
                    reviewPanel.querySelector('h2')?.focus();
                }
            }
        });
    });

    const chatMessage = document.getElementById('chatMessage');
    const chatForm = chatMessage?.closest('form');
    if (chatMessage && chatForm) {
        chatMessage.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                chatForm.requestSubmit();
            }
        });
    }

    document.querySelectorAll('[data-rating-notification]').forEach((notifications) => {
        const badge = notifications.querySelector('.site-header-notification-badge');
        const badgeCount = badge?.textContent.trim();
        const seenCountKey = `rentease-notification-badge-seen-${notifications.dataset.accountId}`;
        try {
            if (badgeCount && localStorage.getItem(seenCountKey) === badgeCount) {
                badge.remove();
            }
        } catch (error) {
            console.error('Unable to restore the notification badge seen state.', error);
        }

        notifications.addEventListener('toggle', async () => {
            if (!notifications.open || notifications.dataset.ratingSeen === 'true') {
                return;
            }

            const currentBadge = notifications.querySelector('.site-header-notification-badge');
            const currentBadgeCount = currentBadge?.textContent.trim();
            if (currentBadgeCount) {
                try {
                    localStorage.setItem(seenCountKey, currentBadgeCount);
                    currentBadge.remove();
                } catch (error) {
                    console.error('Unable to save the notification badge seen state.', error);
                }
            }

            const dot = notifications.querySelector('.site-header-notification-dot');
            if (!dot) {
                notifications.dataset.ratingSeen = 'true';
                return;
            }

            try {
                const response = await fetch('rental-rating-notifications.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ csrf_token: notifications.dataset.csrfToken }),
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'The rating notification could not be marked as seen.');
                }

                dot.remove();
                notifications.dataset.ratingSeen = 'true';
                notifications.querySelector('summary')?.setAttribute(
                    'aria-label',
                    'Rental rating reminders have been seen'
                );
            } catch (error) {
                console.error('Unable to mark rating notifications as seen.', error);
            }
        });
    });

    const normalizeSearchText = (value) => String(value)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase();

    document.querySelectorAll('[data-listing-overview]').forEach((overview) => {
        const controls = overview.querySelector('[data-listing-overview-controls]');
        const searchInput = overview.querySelector('[data-listing-overview-search]');
        const statusFilter = overview.querySelector('[data-listing-overview-status]');
        const emptyMessage = overview.querySelector('[data-listing-overview-empty]');
        const countLabel = overview.querySelector('[data-listing-overview-count]');
        const listingCards = Array.from(overview.querySelectorAll('.listing-overview-card'));

        if (!controls || !searchInput || !statusFilter || !emptyMessage || !countLabel || !listingCards.length) {
            return;
        }

        const filterListings = () => {
            const query = normalizeSearchText(searchInput.value.trim());
            const selectedStatus = statusFilter.value;
            let visibleCount = 0;

            listingCards.forEach((card) => {
                const matches = normalizeSearchText(card.dataset.search || card.textContent).includes(query)
                    && (!selectedStatus || card.dataset.status === selectedStatus);
                card.hidden = !matches;
                if (matches) {
                    visibleCount += 1;
                }
            });

            emptyMessage.hidden = visibleCount > 0;
            countLabel.textContent = visibleCount === listingCards.length
                ? `${visibleCount} listings`
                : `${visibleCount} of ${listingCards.length} listings`;
        };

        controls.hidden = false;
        searchInput.addEventListener('input', filterListings);
        statusFilter.addEventListener('change', filterListings);
        filterListings();
    });

    document.querySelectorAll('[data-listing-picker]').forEach((picker) => {
        const controls = picker.querySelector('[data-listing-picker-controls]');
        const searchInput = picker.querySelector('[data-listing-search]');
        const statusFilter = picker.querySelector('[data-listing-status-filter]');
        const listingSelect = picker.querySelector('[data-listing-select]');
        const emptyMessage = picker.querySelector('[data-listing-search-empty]');

        if (!controls || !searchInput || !statusFilter || !listingSelect || !emptyMessage) {
            return;
        }

        const listingOptions = Array.from(listingSelect.options).filter((option) => option.value !== '');
        const filterListings = () => {
            const query = normalizeSearchText(searchInput.value.trim());
            const selectedStatus = statusFilter.value;
            let visibleCount = 0;

            listingOptions.forEach((option) => {
                const matches = normalizeSearchText(option.dataset.search || option.textContent).includes(query)
                    && (!selectedStatus || option.dataset.status === selectedStatus);
                option.hidden = !matches;
                if (matches) {
                    visibleCount += 1;
                }
            });

            const selectedOption = listingSelect.selectedOptions[0];
            if (selectedOption && selectedOption.value && selectedOption.hidden) {
                listingSelect.value = '';
            }

            emptyMessage.hidden = visibleCount > 0;
        };

        controls.hidden = false;
        searchInput.addEventListener('input', filterListings);
        statusFilter.addEventListener('change', filterListings);
        filterListings();
    });

    document.querySelectorAll('[data-renter-place-toggle]').forEach((toggle) => {
        const details = document.getElementById(toggle.getAttribute('aria-controls'));
        if (!details) {
            return;
        }

        toggle.addEventListener('click', () => {
            const isExpanded = toggle.getAttribute('aria-expanded') === 'true';
            toggle.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
            details.hidden = isExpanded;
        });
    });

    // Password Visibility Toggle
    const togglePasswordBtn = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('accessKey');

    if (togglePasswordBtn && passwordInput) {
        togglePasswordBtn.addEventListener('click', () => {
            const isPassword = passwordInput.getAttribute('type') === 'password';
            passwordInput.setAttribute('type', isPassword ? 'text' : 'password');
            
            const icon = togglePasswordBtn.querySelector('i');
            if (icon) {
                icon.className = isPassword ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
            }
        });
    }

    // Client-side Form Validation
    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', (event) => {
            const emailInput = document.getElementById('emailAddress');
            const emailValue = emailInput.value.trim();

            if (!emailValue || !emailValue.includes('@')) {
                event.preventDefault();
                alert('Please enter a valid email address.');
                emailInput.focus();
            }
        });
    }

    const homeSearchInput = document.getElementById('homeSearch');
    const homeSearchForm = homeSearchInput ? homeSearchInput.form : null;
    const homeSearchList = document.getElementById('homeSearchSuggestions');
    const homeSearchData = document.getElementById('home-search-data');

    if (homeSearchInput && homeSearchForm && homeSearchList && homeSearchData) {
        const searchListings = JSON.parse(homeSearchData.textContent);
        const categoryInput = document.getElementById('homeCategory');
        const miniSearchForm = document.querySelector('[data-home-search-mini]');
        const miniSearchInput = document.getElementById('homeSearchMini');
        const miniCategoryInput = document.getElementById('homeCategoryMini');
        let activeSuggestion = -1;
        let visibleSuggestions = [];

        const syncMiniSearch = () => {
            if (miniSearchInput) {
                miniSearchInput.value = homeSearchInput.value;
            }
            if (miniCategoryInput && categoryInput) {
                miniCategoryInput.value = categoryInput.value;
            }
        };

        const closeSuggestions = () => {
            homeSearchList.hidden = true;
            homeSearchInput.setAttribute('aria-expanded', 'false');
            homeSearchInput.removeAttribute('aria-activedescendant');
            activeSuggestion = -1;
            visibleSuggestions = [];
            homeSearchForm.classList.remove('home-search--suggestions-open');
            homeSearchForm.style.removeProperty('--search-suggestion-clearance');
        };

        const getOptions = () => Array.from(homeSearchList.querySelectorAll('[role="option"]'));

        const setActiveSuggestion = (index) => {
            const options = getOptions();
            if (!options.length) {
                return;
            }

            activeSuggestion = (index + options.length) % options.length;
            options.forEach((option, optionIndex) => {
                option.setAttribute('aria-selected', optionIndex === activeSuggestion ? 'true' : 'false');
            });
            homeSearchInput.setAttribute('aria-activedescendant', options[activeSuggestion].id);
            options[activeSuggestion].scrollIntoView({ block: 'nearest' });
        };

        const chooseSuggestion = (listing) => {
            homeSearchInput.value = listing.title;
            closeSuggestions();
            if (typeof homeSearchForm.requestSubmit === 'function') {
                homeSearchForm.requestSubmit();
            } else {
                homeSearchForm.submit();
            }
        };

        const renderSuggestions = () => {
            const query = homeSearchInput.value.trim().toLocaleLowerCase();
            if (query.length < 2) {
                closeSuggestions();
                return;
            }

            const selectedCategory = categoryInput ? categoryInput.value : '';
            const matches = searchListings
                .filter((listing) => {
                    if (selectedCategory && listing.property_type !== selectedCategory) {
                        return false;
                    }

                    return [listing.title, listing.address, listing.city, listing.property_type]
                        .some((value) => String(value).toLocaleLowerCase().includes(query));
                })
                .sort((first, second) => {
                    const rank = (listing) => {
                        const title = listing.title.toLocaleLowerCase();
                        const city = listing.city.toLocaleLowerCase();
                        if (title.startsWith(query)) {
                            return 0;
                        }
                        if (city.startsWith(query)) {
                            return 1;
                        }
                        return 2;
                    };
                    return rank(first) - rank(second);
                })
                .slice(0, 6);

            homeSearchList.replaceChildren();
            activeSuggestion = -1;
            if (!matches.length) {
                closeSuggestions();
                return;
            }
            visibleSuggestions = matches;

            matches.forEach((listing, index) => {
                const option = document.createElement('button');
                option.type = 'button';
                option.id = `homeSearchOption-${index}`;
                option.className = 'home-search-suggestion';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.tabIndex = -1;

                const title = document.createElement('strong');
                title.className = 'home-search-suggestion-title';
                title.textContent = listing.title;

                const details = document.createElement('span');
                details.className = 'home-search-suggestion-details';
                details.textContent = `${listing.city} · ${listing.property_type}`;

                option.append(title, details);
                option.addEventListener('pointerdown', (event) => event.preventDefault());
                option.addEventListener('click', () => chooseSuggestion(listing));
                homeSearchList.append(option);
            });

            homeSearchList.hidden = false;
            homeSearchInput.setAttribute('aria-expanded', 'true');
            homeSearchForm.style.setProperty(
                '--search-suggestion-clearance',
                `${homeSearchList.offsetHeight + 16}px`
            );
            homeSearchForm.classList.add('home-search--suggestions-open');
        };

        homeSearchInput.addEventListener('input', () => {
            syncMiniSearch();
            renderSuggestions();
        });
        homeSearchInput.addEventListener('focus', renderSuggestions);
        homeSearchInput.addEventListener('keydown', (event) => {
            if (homeSearchList.hidden) {
                return;
            }

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                setActiveSuggestion(activeSuggestion + 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                setActiveSuggestion(activeSuggestion < 0 ? getOptions().length - 1 : activeSuggestion - 1);
            } else if (event.key === 'Enter' && activeSuggestion >= 0) {
                event.preventDefault();
                chooseSuggestion(visibleSuggestions[activeSuggestion]);
            } else if (event.key === 'Escape') {
                closeSuggestions();
            }
        });
        if (categoryInput) {
            categoryInput.addEventListener('change', () => {
                syncMiniSearch();
                renderSuggestions();
            });
        }
        if (miniSearchForm && miniSearchInput && miniCategoryInput && categoryInput) {
            miniSearchForm.addEventListener('submit', (event) => {
                event.preventDefault();
                homeSearchInput.value = miniSearchInput.value;
                categoryInput.value = miniCategoryInput.value;
                if (typeof homeSearchForm.requestSubmit === 'function') {
                    homeSearchForm.requestSubmit();
                } else {
                    homeSearchForm.submit();
                }
            });
        }
        homeSearchForm.addEventListener('submit', closeSuggestions);
        document.addEventListener('pointerdown', (event) => {
            if (!homeSearchForm.contains(event.target)) {
                closeSuggestions();
            }
        });
    }

    document.querySelectorAll('[data-rental-date-fields]').forEach((dateFields) => {
        const checkInInput = dateFields.querySelector('#rentalCheckIn');
        const checkOutInput = dateFields.querySelector('#rentalCheckOut');
        const calendar = dateFields.querySelector('[data-rental-calendar]');
        const fallback = dateFields.querySelector('[data-calendar-fallback]');

        if (!checkInInput || !checkOutInput || !calendar || !fallback) {
            return;
        }

        const calendarGrid = calendar.querySelector('[data-calendar-grid]');
        const monthLabel = calendar.querySelector('[data-calendar-month]');
        const previousButton = calendar.querySelector('[data-calendar-previous]');
        const nextButton = calendar.querySelector('[data-calendar-next]');
        const calendarStatus = calendar.querySelector('[data-calendar-status]');
        const checkInDateButton = calendar.querySelector('[data-select-date="check-in"]');
        const checkOutDateButton = calendar.querySelector('[data-select-date="check-out"]');
        const checkInDisplay = calendar.querySelector('[data-date-display="check-in"]');
        const checkOutDisplay = calendar.querySelector('[data-date-display="check-out"]');
        const todayParts = calendar.dataset.today.split('-').map(Number);
        const minimumCheckInParts = calendar.dataset.minimumCheckIn.split('-').map(Number);

        if (
            !calendarGrid || !monthLabel || !previousButton || !nextButton
            || !calendarStatus || !checkInDateButton || !checkOutDateButton
            || !checkInDisplay || !checkOutDisplay || todayParts.length !== 3
            || minimumCheckInParts.length !== 3
        ) {
            return;
        }

        const toDate = (value) => {
            const parts = value.split('-').map(Number);
            if (parts.length !== 3 || parts.some(Number.isNaN)) {
                return null;
            }

            const date = new Date(parts[0], parts[1] - 1, parts[2]);
            return toISODate(date) === value ? date : null;
        };
        const toISODate = (date) => {
            const year = date.getFullYear();
            const month = String(date.getMonth() + 1).padStart(2, '0');
            const day = String(date.getDate()).padStart(2, '0');
            return `${year}-${month}-${day}`;
        };
        const monthlyAnniversary = (startDate, months) => {
            const targetMonth = new Date(startDate.getFullYear(), startDate.getMonth() + months, 1);
            const lastDay = new Date(targetMonth.getFullYear(), targetMonth.getMonth() + 1, 0).getDate();
            return new Date(
                targetMonth.getFullYear(),
                targetMonth.getMonth(),
                Math.min(startDate.getDate(), lastDay),
            );
        };
        const isMonthlyAnniversary = (startValue, endValue) => {
            const startDate = toDate(startValue);
            const endDate = toDate(endValue);
            if (!startDate || !endDate) {
                return false;
            }

            const monthOffset = (
                (endDate.getFullYear() - startDate.getFullYear()) * 12
            ) + (endDate.getMonth() - startDate.getMonth());
            return monthOffset > 0 && toISODate(monthlyAnniversary(startDate, monthOffset)) === endValue;
        };
        const today = new Date(todayParts[0], todayParts[1] - 1, todayParts[2]);
        const minimumCheckInDate = new Date(
            minimumCheckInParts[0],
            minimumCheckInParts[1] - 1,
            minimumCheckInParts[2],
        );
        const displayDate = new Intl.DateTimeFormat(undefined, {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
        });
        const displayMonth = new Intl.DateTimeFormat(undefined, {
            month: 'long',
            year: 'numeric',
        });
        let checkIn = toDate(checkInInput.value) ? checkInInput.value : '';
        let checkOut = toDate(checkOutInput.value) ? checkOutInput.value : '';
        if (checkIn && checkIn < calendar.dataset.minimumCheckIn) {
            checkIn = '';
        }
        if (!checkIn || !checkOut || !isMonthlyAnniversary(checkIn, checkOut)) {
            checkOut = '';
        }

        let selectionMode = checkIn && !checkOut ? 'check-out' : 'check-in';
        let visibleMonth = checkIn
            ? toDate(checkIn)
            : minimumCheckInDate;
        visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth(), 1);

        const updateInputs = () => {
            checkInInput.value = checkIn;
            checkOutInput.value = checkOut;

            const checkInDate = toDate(checkIn);
            checkOutInput.min = checkInDate
                ? toISODate(monthlyAnniversary(checkInDate, 1))
                : calendar.dataset.minimumCheckIn;

            checkInDisplay.textContent = checkInDate ? displayDate.format(checkInDate) : 'Choose date';
            checkOutDisplay.textContent = checkOut ? displayDate.format(toDate(checkOut)) : 'Choose date';
            checkInDateButton.setAttribute('aria-pressed', selectionMode === 'check-in' ? 'true' : 'false');
            checkOutDateButton.setAttribute('aria-pressed', selectionMode === 'check-out' ? 'true' : 'false');
        };

        const renderCalendar = (focusDate) => {
            const year = visibleMonth.getFullYear();
            const month = visibleMonth.getMonth();
            const firstDay = new Date(year, month, 1);
            const daysInMonth = new Date(year, month + 1, 0).getDate();
            const leadingDays = (firstDay.getDay() + 6) % 7;
            const fragment = document.createDocumentFragment();
            const firstAllowedMonth = new Date(
                minimumCheckInDate.getFullYear(),
                minimumCheckInDate.getMonth(),
                1,
            );

            monthLabel.textContent = displayMonth.format(firstDay);
            previousButton.disabled = visibleMonth <= firstAllowedMonth;
            calendarGrid.replaceChildren();

            for (let blank = 0; blank < leadingDays; blank += 1) {
                const spacer = document.createElement('span');
                spacer.className = 'rental-calendar-empty';
                spacer.setAttribute('aria-hidden', 'true');
                fragment.appendChild(spacer);
            }

            for (let day = 1; day <= daysInMonth; day += 1) {
                const date = new Date(year, month, day);
                const isoDate = toISODate(date);
                const button = document.createElement('button');
                const isStart = isoDate === checkIn;
                const isEnd = isoDate === checkOut;
                const isInRange = checkIn && checkOut && isoDate > checkIn && isoDate < checkOut;
                const isToday = isoDate === calendar.dataset.today;
                const isInvalidMonthlyCheckout = selectionMode === 'check-out'
                    && checkIn
                    && !isMonthlyAnniversary(checkIn, isoDate);

                button.type = 'button';
                button.className = 'rental-calendar-day';
                button.dataset.date = isoDate;
                button.textContent = String(day);
                button.setAttribute('aria-label', displayDate.format(date));
                if (isStart || isEnd) {
                    button.setAttribute('aria-pressed', 'true');
                    button.classList.add(isStart ? 'rental-calendar-day--start' : 'rental-calendar-day--end');
                } else {
                    button.setAttribute('aria-pressed', 'false');
                }
                if (isInRange) {
                    button.classList.add('rental-calendar-day--in-range');
                }
                if (isToday) {
                    button.classList.add('rental-calendar-day--today');
                    button.setAttribute('aria-current', 'date');
                }
                if (isoDate < calendar.dataset.minimumCheckIn || isInvalidMonthlyCheckout) {
                    button.disabled = true;
                }
                button.addEventListener('click', () => {
                    if (selectionMode === 'check-in' || !checkIn || isoDate <= checkIn) {
                        if (isoDate < calendar.dataset.minimumCheckIn) {
                            return;
                        }
                        checkIn = isoDate;
                        checkOut = '';
                        selectionMode = 'check-out';
                        calendarStatus.textContent = 'Move-in selected. Choose a monthly anniversary for move-out.';
                    } else if (isMonthlyAnniversary(checkIn, isoDate)) {
                        checkOut = isoDate;
                        calendarStatus.textContent = 'Your monthly rental dates are selected. Choose Move-in to start over or Move-out to change the term.';
                    } else {
                        calendarStatus.textContent = 'Move-out must be on the same day in a later month (or the last day of a shorter month).';
                        return;
                    }

                    updateInputs();
                    renderCalendar(isoDate);
                });
                fragment.appendChild(button);
            }

            calendarGrid.appendChild(fragment);
            if (focusDate) {
                const focusedDay = calendarGrid.querySelector(`[data-date="${focusDate}"]`);
                if (focusedDay) {
                    focusedDay.focus();
                }
            }
        };

        calendar.querySelectorAll('[data-select-date]').forEach((button) => {
            button.addEventListener('click', () => {
                selectionMode = button.dataset.selectDate;
                calendarStatus.textContent = selectionMode === 'check-in'
                    ? 'Choose a move-in date. This will reset the current range.'
                    : checkIn
                        ? 'Choose a move-out date on a later monthly anniversary.'
                        : 'Choose a move-in date first.';
                updateInputs();
            });
        });
        previousButton.addEventListener('click', () => {
            visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth() - 1, 1);
            renderCalendar();
        });
        nextButton.addEventListener('click', () => {
            visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth() + 1, 1);
            renderCalendar();
        });
        calendarGrid.addEventListener('keydown', (event) => {
            const stepByKey = {
                ArrowLeft: -1,
                ArrowRight: 1,
                ArrowUp: -7,
                ArrowDown: 7,
            };
            const step = stepByKey[event.key];
            const activeDate = event.target.dataset.date;
            if (!step || !activeDate) {
                return;
            }

            event.preventDefault();
            const target = toDate(activeDate);
            target.setDate(target.getDate() + step);
            if (toISODate(target) < calendar.dataset.minimumCheckIn) {
                return;
            }
            if (target.getMonth() !== visibleMonth.getMonth() || target.getFullYear() !== visibleMonth.getFullYear()) {
                visibleMonth = new Date(target.getFullYear(), target.getMonth(), 1);
            }
            renderCalendar(toISODate(target));
        });
        dateFields.closest('form').addEventListener('submit', (event) => {
            if (
                !checkIn
                || checkIn < calendar.dataset.minimumCheckIn
                || !checkOut
                || !isMonthlyAnniversary(checkIn, checkOut)
            ) {
                event.preventDefault();
                selectionMode = !checkIn ? 'check-in' : 'check-out';
                calendarStatus.textContent = !checkIn || checkIn < calendar.dataset.minimumCheckIn
                    ? 'Choose a move-in date at least 4 days from today before sending your request.'
                    : 'Choose a move-out date on the same day in a later month before sending your request.';
                updateInputs();
                calendar.querySelector(`[data-select-date="${selectionMode}"]`).focus();
            }
        });

        fallback.hidden = true;
        checkInInput.required = false;
        checkOutInput.required = false;
        calendar.hidden = false;
        updateInputs();
        calendarStatus.textContent = checkIn && checkOut
            ? 'Your monthly rental dates are selected. Choose Move-in to start over or Move-out to change the term.'
            : checkIn
                ? 'Move-in selected. Choose a monthly anniversary for move-out.'
                : 'Choose a move-in date.';
        renderCalendar();
    });

    document.querySelectorAll('[data-dashboard-tabs]').forEach((dashboard) => {
        const tabs = Array.from(dashboard.querySelectorAll('[data-owner-tab]'));
        const panels = Array.from(dashboard.querySelectorAll('[data-owner-panel]'));
        if (!tabs.length || tabs.length !== panels.length) {
            return;
        }

        const findTab = (name) => tabs.find((tab) => tab.dataset.ownerTab === name);
        const activateTab = (tab, focus = false) => {
            if (!tab) {
                return;
            }

            const activePanel = panels.find((panel) => panel.dataset.ownerPanel === tab.dataset.ownerTab);
            if (!activePanel) {
                return;
            }

            tabs.forEach((candidate) => {
                const isActive = candidate === tab;
                candidate.setAttribute('aria-selected', isActive ? 'true' : 'false');
                candidate.tabIndex = isActive ? 0 : -1;
            });
            panels.forEach((panel) => {
                panel.hidden = panel !== activePanel;
            });
            if (focus) {
                tab.focus();
            }
        };
        const updateHash = (tab) => {
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', `#${tab.dataset.ownerTab}`);
            }
        };
        const initialTab = findTab(window.location.hash.slice(1))
            || tabs.find((tab) => tab.getAttribute('aria-selected') === 'true')
            || tabs[0];

        activateTab(initialTab);
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => {
                activateTab(tab);
                updateHash(tab);
            });
            tab.addEventListener('keydown', (event) => {
                let nextIndex = index;
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    nextIndex = (index + 1) % tabs.length;
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                    nextIndex = (index - 1 + tabs.length) % tabs.length;
                } else if (event.key === 'Home') {
                    nextIndex = 0;
                } else if (event.key === 'End') {
                    nextIndex = tabs.length - 1;
                } else {
                    return;
                }

                event.preventDefault();
                activateTab(tabs[nextIndex], true);
                updateHash(tabs[nextIndex]);
            });
        });
        window.addEventListener('hashchange', () => {
            activateTab(findTab(window.location.hash.slice(1)));
        });
    });

});