class YespoExportData {
	constructor(productSync = null, exportSync = null) {
		// the product sync and the Contacts / Orders sections follow the key check and the key save of this page
		this.productSync = productSync;
		if (productSync) productSync.onUnauthorized = () => {
			this.updateStatusLine('warning', this.statusUnauthorized);
			this.exportSync?.onIdleReason(productSync.state.idle_reason);
		};
		this.exportSync = exportSync;
		if (exportSync) {
			exportSync.onStatus = run => this.applyStatusLines(run);
			exportSync.onUnauthorized = () => this.productSync?.onIdleReason(exportSync.run.idle_reason);
			exportSync.onRestart = () => this.getNumberDataExport();
		}

		this.error = yespoVars.error;
		//this.error401 = yespoVars.error401;
		this.error401 = yespoVars.invalidAPIKey;
		// texts of the status line of the page, which the key check updates (the line itself is printed by PHP)
		this.statusConnected = yespoVars.statusConnected;
		this.statusUnauthorized = yespoVars.statusUnauthorized;
		this.statusNoKey = yespoVars.statusNoKey;
		this.trackerAdded = yespoVars.trackerAdded;
		this.webPushAdded = yespoVars.webPushAdded;
		this.pluginUrl = yespoVars.pluginUrl;
		this.ajaxUrl = yespoVars.ajaxUrl;

		this.getScriptButtonText = yespoVars.getScriptButtonText;
		this.getScriptSpanText = yespoVars.getScriptSpanText;
		this.getTrackingScriptNonce = yespoVars.getTrackingScriptNonce;
		this.getWebpushScriptNonce = yespoVars.getWebpushScriptNonce;

		this.setConfiguringWebtrackingTitle = yespoVars.setConfiguringWebtrackingTitle;
		this.setConfiguringTrackingScriptNonce = yespoVars.setConfiguringTrackingScriptNonce;
		this.setConfiguringWebtrackingSpanText = yespoVars.setConfiguringWebtrackingSpanText;
		this.setConfiguringWebtrackingButtonTextEnable = yespoVars.setConfiguringWebtrackingButtonTextEnable;
		this.setConfiguringWebtrackingButtonTextDisable = yespoVars.setConfiguringWebtrackingButtonTextDisable;
		this.getWebtrackingStatus = yespoVars.getWebtrackingStatus;
		this.setConfiguringWebtrackingScript = '#setConfiguringWebtrackingScript';

		this.getTryAgainText = yespoVars.getTryAgainText;
		this.getTryAgainWebtrackingSpanText = yespoVars.getTryAgainWebtrackingSpanText;
		this.getTryAgainWebpushSpanText = yespoVars.getTryAgainWebpushSpanText;
		this.getTryAgainSpanLinkText = yespoVars.getTryAgainSpanLinkText;
		this.yespoLinkSupport = yespoVars.yespoLinkSupport;
		this.getCurrentStatus500Nonce = yespoVars.getCurrentStatus500Nonce;

		this.yespoGetAccountYespoNameNonce = yespoVars.yespoGetAccountYespoNameNonce;
		this.yespoCheckApiAuthorizationYespoNonce = yespoVars.yespoCheckApiAuthorizationYespoNonce;
		this.yespoGetUsersTotalExportNonce = yespoVars.yespoGetUsersTotalExportNonce;

		this.nonceApiKeyForm = yespoVars.nonceApiKeyForm;
		this.apiKeyValue = yespoVars.apiKeyValue;
		this.apiKeyText = yespoVars.apiKeyText + ' ';
		this.yespoLink = yespoVars.yespoLink;
		this.yespoLinkText = yespoVars.yespoLinkText;

		this.yespoApiKey = yespoVars.yespoApiKey;
		this.synchronize = yespoVars.synchronize;

		this.getAccountYespoName();
		this.checkAuthorization();
	}

	// get top account name
	getAccountYespoName(){
		this.getRequest('yespo_get_account_yespo_name', 'yespo_get_account_yespo_name_nonce', this.yespoGetAccountYespoNameNonce, (response) => {
			response = JSON.parse(response);
			if(document.querySelector('.panelUser') && response.username !== undefined) document.querySelector('.panelUser').textContent=response.username;
		});
	}

	/**
	 * check authomatic authorization
	 **/

	async queueProcess(tracker, webpush, webpushLine) {
		try {
			const response = await this.getNumberDataExport();

			if (response === true && tracker === true && webpush !== 500) {
				this.addSuccessMessage(this.trackerAdded);
				this.addConfiguringWebtrackingForm();
			} else if (response === true && tracker === false) this.addErrorWebtrackingForm();

			if (response === true) this.showWebpushResult(webpush, webpushLine);
			//else this.showGetTrackingForm(); //show web tracking form
			//this.getCurrentStatus500();
			this.startPollingStatus500();
		} catch (error) {
			console.error('Error in processData:', error);
		}
	}

	checkAuthorization(){
		this.getRequest('yespo_check_api_authorization_yespo', 'yespo_check_api_authorization_yespo_nonce', this.yespoCheckApiAuthorizationYespoNonce,  (response) => {
			response = JSON.parse(response);
			const auth = (response.data && response.data.auth) ? response.data.auth : '';
			this.productSync?.onKeyCheck(auth);
			// the first line of the status panel follows the answer (no reload), unless the progress knows better
			if(this.exportSync?.onKeyCheck(auth) !== false) {
				if(response.success && auth === 'success') this.updateStatusLine('success', this.statusConnected);
				else if(auth === 'incorrect') this.updateStatusLine('warning', this.statusUnauthorized);
				else if(auth === 'account_taken') this.updateStatusLine('warning', response.data.message);
				else if(auth === 'no_key') this.updateStatusLine('info', this.statusNoKey);
			}
			if(response.success && auth === 'success'){
				this.queueProcess(response.data.tracker, response.data.webpush, response.data.webpush_line);
			} else if(auth === 'unavailable') {
				// Yespo does not answer: the stored key may be fine, so there is no form
				this.showAuthMessage(response.data.message);
			} else {
				// no key, key rejected (401) or the account is taken by another site: the form, with the reason if there is one
				this.showApiKeyForm();
				this.startExportEventListener();
				if(auth === 'incorrect') this.showKeyFormMessage(this.error401);
				else if(auth === 'account_taken') this.showKeyFormMessage(response.data.message);
			}
		}, (xhr) => {
			this.showAuthMessage(this.getResponseMessage(xhr));
		});
	}

	// a line of the status panel printed by PHP, the state line unless another one is given: its type and text
	updateStatusLine(type, text, line = document.querySelector('.yespoStatusMain')){
		if (!line || !text) return;
		line.classList.remove('notice-success', 'notice-info', 'notice-warning', 'notice-error');
		line.classList.add('notice-' + type);
		const place = line.querySelector('.yespoStatusText');
		if (place) place.textContent = text;
	}

	// the web push line of the status panel: the text and type come from the server (the stored state), as on page load
	updateWebpushStatusLine(webpushLine){
		if (!webpushLine || !webpushLine.text) return;
		let line = document.querySelector('.yespoStatusWebpush');
		if (!line) {
			const lines = document.querySelectorAll('.yespoStatusLine');
			const last = lines[lines.length - 1];
			if (!last) return;
			line = this.createElement('div', { className: 'notice inline yespoStatusLine yespoStatusWebpush' });
			const paragraph = this.createElement('p');
			paragraph.appendChild(this.createElement('span', { className: 'yespoStatusText' }));
			line.appendChild(paragraph);
			last.insertAdjacentElement('afterend', line);
		}
		line.classList.remove('notice-success', 'notice-info', 'notice-warning', 'notice-error');
		line.classList.add('notice-' + (webpushLine.type || 'info'));
		const place = line.querySelector('.yespoStatusText');
		if (place) place.textContent = webpushLine.text;
	}

	// The lines of the status panel that follow the sending (the state, the account pause, the pending data update), as an
	// answer about the export progress gives them.
	applyStatusLines(run){
		const main = document.querySelector('.yespoStatusMain');
		if (!main || !run.status_lines) return;

		const [state, ...limits] = run.status_lines;
		this.updateStatusLine(state.type, state.text);
		// an idle site has the state line only, as on page load: the other lines wait until it sends again
		document.querySelectorAll('.yespoStatusLine:not(.yespoStatusMain)').forEach(line => line.hidden = !!run.idle_reason);

		let previous = main;
		['yespoStatusPause', 'yespoStatusMigrating'].forEach(name => {
			const data = limits.find(item => item.class === name);
			let line = document.querySelector('.' + name);
			if (!data) {
				line?.remove();
				return;
			}
			if (!line) {
				line = this.createElement('div', { className: 'notice inline yespoStatusLine ' + name });
				const paragraph = this.createElement('p');
				paragraph.appendChild(this.createElement('span', { className: 'yespoStatusText' }));
				line.appendChild(paragraph);
				previous.insertAdjacentElement('afterend', line);
			}
			this.updateStatusLine(data.type, data.text, line);
			previous = line;
		});
	}

	// web push after a key check, a key save, "try again" or the poll: what the stored state says (the status line), one message
	// at a time. webpush: true - installed, false - not installed and the failure form is due, anything else - no change.
	showWebpushResult(webpush, webpushLine){
		if (webpushLine && webpushLine.text) this.updateWebpushStatusLine(webpushLine);

		// "unavailable" is Yespo's answer: neither a success message nor the try again form (a failure that can go away) fits it
		if (webpushLine && webpushLine.text && webpushLine.type === 'warning') {
			this.removeWebpushMessages();
			return;
		}

		if (webpush === true) {
			this.removeWebpushMessages();
			this.addSuccessMessage(this.webPushAdded);
		} else if (webpush === false) {
			this.removeWebpushMessages(true);
			if (!document.getElementById('errorWebpushSection')) this.addErrorWebpushForm();
		}
	}

	// remove the web push messages of the page: the success message and, unless the form is to stay, the try again form
	removeWebpushMessages(keepForm = false){
		if (!keepForm) document.getElementById('errorWebpushSection')?.remove();
		document.querySelectorAll('.settingsSection .sectionBodySuccess').forEach(section => {
			if (section.querySelector('.messageTextSuccess')?.textContent === this.webPushAdded) section.remove();
		});
	}

	// message in the place of the key form (the form is not shown)
	showAuthMessage(message){
		const sectionBody = this.createElement('div', { className: 'sectionBody sectionBodyAuth' });
		const formBlock = this.createElement('div', { className: 'formBlock' });
		const errorBlock = this.createElement('div', { className: 'errorAPiKey' });
		errorBlock.appendChild(this.createElement('p', {}, message));
		formBlock.appendChild(errorBlock);
		sectionBody.appendChild(formBlock);

		const mainContainer = document.querySelector('.settingsSection');
		if (mainContainer) {
			mainContainer.innerHTML = '';
			mainContainer.appendChild(sectionBody);
		}
	}

	// message under the field of the key form
	showKeyFormMessage(message){
		const place = document.querySelector('.sendYespoAuthData');
		if (!place || !message) return;
		place.innerHTML = '';
		const errorBlock = this.createElement('div', { className: 'errorAPiKey' });
		errorBlock.appendChild(this.createElement('p', {}, message));
		place.appendChild(errorBlock);
	}

	// text of an error answer of the server (JSON with a message), a general one otherwise
	getResponseMessage(xhr){
		try {
			const response = JSON.parse(xhr.responseText);
			if (response.data && response.data.message) return response.data.message;
		} catch (error) {}
		return this.error;
	}

	/***
	 * Get Webtracking Script *
	 * **/
	getWebtrackingEventListener() {

		if(document.querySelector('#configuringWebtracking')) {
			let form = document.querySelector('#configuringWebtracking');
			if (!form.dataset.listenerAdded) {
				form.addEventListener('submit', (event) => {
					event.preventDefault();
					document
						.querySelector(this.setConfiguringWebtrackingScript)
						?.setAttribute('disabled', 'true');

					const parser = new DOMParser();
					const doc = parser.parseFromString(
						this.setConfiguringTrackingScriptNonce,
						'text/html'
					);
					const nonce = doc.querySelector('input')?.value;

					this.changeConfigurationStatus(
						'change_configuration_status',
						'webtracking',
						'yespo_set_configuring_webtracking_script_name',
						nonce
					);
				});
				form.dataset.listenerAdded = 'true';
			}
		}

		if(document.querySelector('#tryGetWebtrackingAgain')) {
			let form = document.querySelector('#tryGetWebtrackingAgain');
			if (!form.dataset.listenerAdded) {
				form.addEventListener('submit', (event) => {
					event.preventDefault();
					document.querySelector('#getWebtrackingScript')?.setAttribute('disabled', 'true');
					this.getTryAgainWebtrackingCode();
				});
				form.dataset.listenerAdded = 'true';
			}

		}

		if(document.querySelector('#tryGetWebpushAgain')) {
			let form = document.querySelector('#tryGetWebpushAgain');
			form.addEventListener('submit', (event) => {
				event.preventDefault();
				document.querySelector('#getWebpushScript')?.setAttribute('disabled', 'true');
				this.getTryAgainWebpushCode();
			});
		}
	}

	getWebtrackingCode() {
		const nonceValue = document.querySelector('#yespo_get_tracking_script_nonce')?.value;
		if (nonceValue) {
			return new Promise((resolve, reject) => {
				this.getRequest('yespo_get_webtracking_script_action', 'yespo_get_tracking_script_nonce', nonceValue, (response) => {
					try {
						response = JSON.parse(response);
						if (response?.status === 'success' && response?.tracker === true) {
							document.querySelector('.sectionBodyGetScript')?.remove();
							this.addSuccessMessage(this.trackerAdded);
							this.addConfiguringWebtrackingForm();
						} else {
							document.querySelector('.sectionBodyGetScript .formBlock')?.insertAdjacentHTML('beforeend', response.message);
							document.querySelector('#getWebtrackingScript')?.removeAttribute('disabled');
						}
						resolve();
					} catch (error) {
						console.error('Error parsing response:', error);
						reject(error);
					}
				});
			});
		}
	}

	getTryAgainCode({ nonceSelector, actionName, nonceKey, sectionIdToRemove, submitButtonId, successMessage }) {
		const nonceValue = document.querySelector(nonceSelector)?.value;
		if (!nonceValue) return;

		return new Promise((resolve, reject) => {
			this.getRequest(actionName, nonceKey, nonceValue, (response) => {
				try {
					response = JSON.parse(response);
					// web push: the line of the status panel follows the stored state, the failure form goes when Yespo has answered
					if (response && 'webpush_line' in response) this.showWebpushResult(response.webpush === true ? true : undefined, response.webpush_line);
					if (response?.status === 'success' && ((response?.webpush === true && response?.webpush !== 500) || response?.tracker === true)) {
						document.querySelector(`#${sectionIdToRemove}`)?.remove();
						this.addSuccessMessage(successMessage);
					} else if (response?.status === 'error' && (response?.webtracking500 === true || response?.webpush500 === true)) {
						this.startPollingStatus500();// start polling 500 error
						if(response?.webtracking500) {
							document.querySelector('#getWebtrackingScript')?.setAttribute('disabled', 'false');
							document.querySelector('#errorWebtackingSection')?.remove();
						} else if(response?.webtracking400) {
							document.querySelector('#getWebtrackingScript')?.setAttribute('disabled', 'false');
						}
						if (response?.webpush500) {
							document.querySelector('#getWebpushScript')?.setAttribute('disabled', 'false');
							document.querySelector('#errorWebpushSection')?.remove();
						} else if(response?.webpush400) {
							document.querySelector('#getWebpushScript')?.setAttribute('disabled', 'false');
						}
					} else {
						document.querySelector(`#${submitButtonId}`)?.removeAttribute('disabled');
					}
					resolve();
				} catch (error) {
					console.error('Error parsing response:', error);
					reject(error);
				}
			});
		});
	}

	getTryAgainWebtrackingCode() {
		return this.getTryAgainCode({
			nonceSelector: '#yespo_get_tracking_script_nonce',
			actionName: 'yespo_get_webtracking_script_action',
			nonceKey: 'yespo_get_tracking_script_nonce',
			sectionIdToRemove: 'errorWebtackingSection',
			submitButtonId: 'getWebtrackingScript',
			successMessage: this.trackerAdded
		});
	}

	getTryAgainWebpushCode() {
		return this.getTryAgainCode({
			nonceSelector: '#yespo_get_webpush_script_nonce',
			actionName: 'yespo_get_webpush_script_action',
			nonceKey: 'yespo_get_webpush_script_nonce',
			sectionIdToRemove: 'errorWebpushSection',
			submitButtonId: 'getWebpushScript',
			successMessage: this.webPushAdded
		});
	}

	startPollingStatus500() {
		const poll = () => {
			this.getRequest(
				'yespo_get_current_status_500',
				'yespo_get_current_status_500_nonce',
				this.getCurrentStatus500Nonce,
				(response) => {
					try {
						response = JSON.parse(response);

						if (response.status === 'success') {
							if (response.tracker) {
								const errorWebtrackingSection = document.getElementById('errorWebtackingSection');
								if (!errorWebtrackingSection) this.addErrorWebtrackingForm();
							} else if(response?.webtracking_code === 200) {
								this.addSuccessMessage(this.trackerAdded);
								this.addConfiguringWebtrackingForm();
							}

							// web push as the status line tells it: installed, unavailable, or the failure form is due
							this.showWebpushResult(response.webpush_installed === true ? true : (response.webpush ? false : undefined), response.webpush_line);

							if (response?.webtracking_code === 200 && response?.webpush_code === 200) {
								return;
							}
						}

						setTimeout(poll, 30000);
					} catch (e) {
						console.error('Invalid response format:', e);
						setTimeout(poll, 30000);
					}
				}
			);
		};
		poll();
	}

	/*
	* Methods create html elements
	* */
	createElement(tag, options = {}, ...children) {
		const element = document.createElement(tag);
		for (const [key, value] of Object.entries(options)) {
			if (key.startsWith("data-")) {
				element.setAttribute(key, value);
			} else {
				element[key] = value;
			}
		}
		children.forEach(child => {
			if (typeof child === "string") {
				element.appendChild(document.createTextNode(child));
			} else if (child instanceof Node) {
				element.appendChild(child);
			}
		});
		return element;
	}

	createHeading(level, text, options = {}) {
		return this.createElement(`h${level}`, options, text);
	}

	createParagraph(text, options = {}) {
		return this.createElement("p", options, text);
	}

	createFieldGroup(additionClass = '') {
		const classes = ["field-group"];
		if (additionClass) {
			classes.push(additionClass);
		}
		return this.createElement("div", { className: classes.join(' ') });
	}

	createInputField() {
		return this.createElement("input", { type: 'text', name: "yespo_api_key", id: "api_key", value: this.apiKeyValue });
	}

	createForm(id, method, action) {
		return this.createElement("form", { id, method, action });
	}

	addSuccessMessage(message) {
		const messageContainer = document.querySelector('.settingsSection');

		// Перевірка наявності повідомлення з таким самим текстом
		const existingMessages = messageContainer?.querySelectorAll('.messageTextSuccess');
		const isDuplicate = Array.from(existingMessages || []).some(el => el.textContent === message);
		if (isDuplicate) return; // Якщо вже існує — не додаємо

		const sectionBody = this.createElement('div', { className: 'sectionBody sectionBodySuccess' });
		const formBlock = this.createElement('div', { className: 'formBlock' });
		const fieldGroup = this.createElement('div', { className: 'field-group' });
		const messageNonceSuccess = this.createElement('div', { className: 'messageNonceSuccess' });
		const messageIconSuccess = this.createElement('div', { className: 'messageIconSuccess' });

		const img = this.createElement('img', {
			src: this.pluginUrl + 'assets/images/success.svg',
			width: 24,
			height: 24,
			alt: 'success',
			title: 'success'
		});

		messageIconSuccess.appendChild(img);

		const messageTextSuccess = this.createElement('div', { className: 'messageTextSuccess' }, message);

		messageNonceSuccess.appendChild(messageIconSuccess);
		messageNonceSuccess.appendChild(messageTextSuccess);

		fieldGroup.appendChild(messageNonceSuccess);
		formBlock.appendChild(fieldGroup);
		sectionBody.appendChild(formBlock);

		if (messageContainer) {

			const configForm = document.getElementById('configuringWebtackingSection');

			if (configForm) {
				messageContainer.insertBefore(sectionBody, configForm);
			} else {
				messageContainer.appendChild(sectionBody);
			}
		}
	}

	/** Show error message and button **/
	addErrorForm({ sectionId, formId, nonceId, nonceValue, spanText, submitId, eventListener }) {
		const sectionBody = this.createElement('div', {
			id: sectionId,
			className: 'sectionBody sectionErrorAgain'
		});

		const formBlock = this.createElement('div', { className: 'formBlock' });
		const form = this.createForm(formId, 'post', '');

		const nonceScriptField = this.createElement('div', { id: nonceId });
		nonceScriptField.innerHTML = nonceValue;

		const img = this.createElement('img', {
			src: this.pluginUrl + 'assets/images/erroricon.svg',
			width: 24,
			height: 24,
			alt: 'errorIcon',
			title: 'errorIcon'
		});

		nonceScriptField.appendChild(img);

		const nonceWrapper = this.createElement('div', { className: 'nonce-wrapper' });
		nonceWrapper.appendChild(nonceScriptField);

		const fieldGroup1 = this.createFieldGroup();
		fieldGroup1.appendChild(nonceWrapper);

		const spanEl = this.createElement("span", { className: 'api-key-text' }, spanText);

		const linkEl = this.createElement("a", {
			href: this.yespoLinkSupport,
			target: "_blank"
		}, this.getTryAgainSpanLinkText);

		spanEl.appendChild(document.createTextNode(" "));
		spanEl.appendChild(linkEl);

		fieldGroup1.appendChild(spanEl);

		const fieldGroup2 = this.createFieldGroup();
		const submitButton = this.createElement('input', {
			type: 'submit',
			id: submitId,
			className: 'button button-primary',
			value: this.getTryAgainText
		});
		fieldGroup2.appendChild(submitButton);

		form.append(fieldGroup1, fieldGroup2);
		formBlock.appendChild(form);
		sectionBody.appendChild(formBlock);

		const mainContainer = document.querySelector('.settingsSection');
		if (mainContainer) {
			const configForm = document.getElementById('configuringWebtackingSection');

			if (configForm) {
				mainContainer.insertBefore(sectionBody, configForm);
			} else {
				mainContainer.appendChild(sectionBody);
			}

			eventListener.call(this);
		}
	}

	addConfiguringForm({ sectionId, formId, nonceId, nonceValue, spanText, submitId, eventListener }) {
		const sectionBody = this.createElement('div', {
			id: sectionId,
			className: 'sectionBody sectionConfiguring'
		});

		const formBlock = this.createElement('div', { className: 'formBlock' });
		const form = this.createForm(formId, 'post', '');

		const nonceScriptField = this.createElement('div', { id: nonceId });
		nonceScriptField.innerHTML = nonceValue;

		const nonceWrapper = this.createElement('div', { className: 'nonce-wrapper' });
		nonceWrapper.appendChild(nonceScriptField);

		const fieldGroup2 = this.createFieldGroup('form-wrapper');
		fieldGroup2.appendChild(nonceWrapper);

		const h4 = this.createHeading(4, this.setConfiguringWebtrackingTitle);
		fieldGroup2.appendChild(h4);

		const spanEl = this.createElement("span", { className: 'configuration-span' }, this.setConfiguringWebtrackingSpanText);
		fieldGroup2.appendChild(spanEl);

		const fieldGroup3 = this.createFieldGroup('button-block');

		let buttonText = this.setConfiguringWebtrackingButtonTextEnable;
		if(this.getWebtrackingStatus){
			buttonText = this.setConfiguringWebtrackingButtonTextDisable;
		}
		const submitButton = this.createElement('input', {
			type: 'submit',
			id: submitId,
			className: 'button button-primary',
			value: buttonText
		});
		fieldGroup3.appendChild(submitButton);

		//form.append(fieldGroup1, fieldGroup2, fieldGroup3);
		form.append(fieldGroup2, fieldGroup3);
		formBlock.appendChild(form);
		sectionBody.appendChild(formBlock);

		const mainContainer = document.querySelector('.settingsSection');
		if (mainContainer) {
			mainContainer.appendChild(sectionBody);

			if (typeof eventListener === 'function') {
				eventListener.call(this);
			}
		}
	}


	addErrorWebtrackingForm() {
		this.addErrorForm({
			sectionId: 'errorWebtackingSection',
			formId: 'tryGetWebtrackingAgain',
			nonceId: 'nonceWebtrackingField',
			nonceValue: this.getTrackingScriptNonce,
			spanText: this.getTryAgainWebtrackingSpanText,
			submitId: 'getWebtrackingScript',
			eventListener: this.getWebtrackingEventListener
		});
	}

	addErrorWebpushForm() {
		this.addErrorForm({
			sectionId: 'errorWebpushSection',
			formId: 'tryGetWebpushAgain',
			nonceId: 'nonceWebpushField',
			nonceValue: this.getWebpushScriptNonce,
			spanText: this.getTryAgainWebpushSpanText,
			submitId: 'getWebpushScript',
			eventListener: this.getWebtrackingEventListener
		});
	}

	addConfiguringWebtrackingForm() {
		if (document.getElementById('configuringWebtackingSection')) {
			return;
		}
		this.addConfiguringForm({
			sectionId: 'configuringWebtackingSection',
			formId: 'configuringWebtracking',
			nonceId: 'nonceConfiguringWebtrackingField',
			nonceValue: this.setConfiguringTrackingScriptNonce,
			spanText: this.setConfiguringWebtrackingSpanText,
			submitId: 'setConfiguringWebtrackingScript',
			eventListener: this.getWebtrackingEventListener
		});
	}

	// update button text
	updateConfigButtonState(status, id) {
		const submitButton = document.querySelector(id);

		if (!submitButton) {
			return;
		}

		submitButton.removeAttribute('disabled');

		const textEnable = this.setConfiguringWebtrackingButtonTextEnable ?? 'Enable';
		const textDisable = this.setConfiguringWebtrackingButtonTextDisable ?? 'Disable';

		submitButton.value = Boolean(status) ? textDisable : textEnable;
	}

	/**
	 * AUTHORIZATION FORM **/
	showApiKeyForm() {
		const sectionBody = this.createElement('div', { className: 'sectionBody sectionBodyAuth' });
		const formBlock = this.createElement('div', { className: 'formBlock' });

		let formId = 'checkYespoAuthorization';

		const form = this.createForm(formId, 'post', '');
		const h4 = this.createHeading(4, this.yespoApiKey);

		const fieldGroup0 = this.createFieldGroup();
		const inputApiLine = this.createElement("div", { className: 'inputApiLine' });
		const inputField = this.createInputField();
		const errorAuth = this.createElement("div", { className: 'sendYespoAuthData' });

		inputApiLine.appendChild(inputField);
		inputApiLine.appendChild(errorAuth);
		fieldGroup0.appendChild(inputApiLine);

		const fieldGroup1 = this.createFieldGroup();
		const divEl = this.createElement("div", { className: 'informationText' });
		const spanEl = this.createElement("span", { className: 'api-key-text' }, this.apiKeyText);
		const aEl = this.createElement("a", { href: this.yespoLink }, this.yespoLinkText);
		divEl.appendChild(spanEl);
		divEl.appendChild(aEl);
		fieldGroup1.appendChild(divEl);

		const nonceField = this.createElement('div', { id: 'nonceField' });
		nonceField.innerHTML = this.nonceApiKeyForm;

		const fieldGroup2 = this.createFieldGroup();

		const submitButton = this.createElement('input', { type: 'submit', id: 'sendYespoAuthData', className: 'button button-primary', value: this.synchronize });
		fieldGroup2.appendChild(submitButton);

		form.append(h4, fieldGroup0, fieldGroup1, nonceField, fieldGroup2);
		formBlock.appendChild(form);
		sectionBody.appendChild(formBlock);

		const mainContainer = document.querySelector('.settingsSection');
		if (mainContainer) {
			mainContainer.innerHTML = '';

			if (mainContainer.firstChild) {
				mainContainer.insertBefore(sectionBody, mainContainer.firstChild);
			} else {
				mainContainer.appendChild(sectionBody);
			}

		}
	}


	/*** GET WEB TRACKING SCRIPT FORM ***/
	showGetTrackingForm() {
		const sectionBody = this.createElement('div', { className: 'sectionBody sectionBodyGetScript' });
		const formBlock = this.createElement('div', { className: 'formBlock' });

		let formId = 'startGettingScript';

		const form = this.createForm(formId, 'post', '');

		const nonceScriptField = this.createElement('div', { id: 'nonceScriptField' });
		nonceScriptField.innerHTML = this.getTrackingScriptNonce;

		const fieldGroup1 = this.createFieldGroup();
		const submitButton = this.createElement('input', { type: 'submit', id: 'getWebtrackingScript', className: 'button button-primary', value: this.getScriptButtonText });
		fieldGroup1.appendChild(submitButton);

		const fieldGroup2 = this.createFieldGroup();
		const spanEl = this.createElement("span", { className: 'api-key-text' }, this.getScriptSpanText);
		fieldGroup2.appendChild(spanEl);

		form.append(nonceScriptField, fieldGroup1, fieldGroup2);
		formBlock.appendChild(form);

		sectionBody.appendChild(formBlock);

		const mainContainer = document.querySelector('.settingsSection');
		if (mainContainer) {

			if (mainContainer.firstChild) {
				mainContainer.appendChild(sectionBody);
			} else {
				mainContainer.appendChild(sectionBody);
			}

			this.getWebtrackingEventListener();// webtracking code event
		}
	}

	/*
	* Methods dealing export data
	* */
	eventListeners(){
		document.addEventListener('DOMContentLoaded', () => {
			this.startExportEventListener();
		});
	}

	checkSynchronization(form){
		var spinner = document.getElementById('spinner');
		if (document.getElementById('sendYespoAuthData')) document.getElementById('sendYespoAuthData').disabled = true;
		var xhr = new XMLHttpRequest();
		xhr.open('POST', this.ajaxUrl, true);
		var formData = new FormData(form);
		formData.append('action', 'yespo_check_api_key_esputnik');
		document.querySelector('.sendYespoAuthData').innerHTML = '';
		xhr.send(formData);
		xhr.onreadystatechange = () => {
			if (xhr.readyState === XMLHttpRequest.DONE) {
				if (xhr.status === 200) {
					var response = JSON.parse(xhr.responseText);
					try {
						// the status line follows the answer; a refused or rejected key changes nothing stored, so the line stays
						if(response.status === 'success') this.updateStatusLine('success', this.statusConnected);
						else if(response.status === 'account_taken' && response.idle_text) this.updateStatusLine('warning', response.idle_text);
						// the key is stored in both cases
						if(response.status === 'success' || (response.status === 'account_taken' && response.idle_text)) {
							this.productSync?.onKeySave();
							this.exportSync?.onKeySave();
						}
						if(response.status === 'success') {
							// the key is accepted: the form goes, the messages below take its place
							document.querySelector('.settingsSection .sectionBodyAuth')?.remove();
							if (document.querySelector('.panelUser') && response.username !== '' && response.username !== undefined) document.querySelector('.panelUser').textContent = response.username;
							this.getNumberDataExport();

							if(response.tracker === true) {
								this.addSuccessMessage(this.trackerAdded);
								this.addConfiguringWebtrackingForm();
							} else if(response.tracker === false) this.addErrorWebtrackingForm();

							this.showWebpushResult(response.webpush, response.webpush_line);

							this.startPollingStatus500(); // start polling 500 error

							//else this.showGetTrackingForm(); //show web tracking form
						} else {
							// the site is idle now: the sections read their state again
							if(response.status === 'account_taken' && response.idle_text) this.exportSync?.refresh();
							// key rejected, Yespo unavailable or the account is taken: the message of the server
							document.querySelector('.sendYespoAuthData').innerHTML = response.message;
							if (document.getElementById('sendYespoAuthData')) document.getElementById('sendYespoAuthData').disabled = false;
						}
					} catch (error) {
						console.error('Error:', error);
					}
				} else {
					// the request was refused (for example, the page is too old for its security check)
					this.showKeyFormMessage(this.getResponseMessage(xhr));
					if (document.getElementById('sendYespoAuthData')) document.getElementById('sendYespoAuthData').disabled = false;
				}
			}
		};
	}

	/**
	 * The page asks the server for the initial export: the server starts a run when one is due and answers with the current
	 * (or the last) run; the page counts nothing and starts nothing itself.
	 **/
	getNumberDataExport(){
		return new Promise((resolve) => {
			const ticket = this.exportSync?.start();
			// without an answer the sections read the state with their own request, which starts nothing
			const failed = () => {
				this.exportSync?.refresh();
				resolve(false);
			};
			let answered = false;
			this.getRequest('yespo_get_users_total_export', 'yespo_get_users_total_export_nonce', this.yespoGetUsersTotalExportNonce, (response) => {
				answered = true;
				try {
					this.exportSync?.apply(JSON.parse(response), ticket);
					resolve(true);
				} catch (error) {
					console.error('Error in getNumberDataExport:', error);
					failed();
				}
			}, () => {
				answered = true;
				failed();
			}).then(() => {
				// an empty answer: getRequest() calls neither of the two
				if (answered) return;
				// a late one is dropped like any other answer of an earlier request
				if (ticket !== this.exportSync?.request) return resolve(false);
				this.exportSync?.showFailure();
				failed();
			});
		});
	}

	getRequest(action, nonce, nonceValue, callback, errorCallback = null) {
		return new Promise((resolve, reject) => {
			let xhr = new XMLHttpRequest();
			xhr.open('GET', this.ajaxUrl + '?action=' + action + '&' + nonce + '=' + nonceValue, true);
			xhr.onreadystatechange = function () {
				if (xhr.readyState === 4 && xhr.status === 200) {
					let response = xhr.responseText;
					if (response) {
						callback(response);
					}
					resolve();
				} else if (xhr.readyState === 4 && errorCallback) {
					// an error answer (for example 403) is handed to the caller that asked for it
					errorCallback(xhr);
					resolve();
				}
			};
			xhr.send();
		});
	}

	startExportEventListener() {
		if(document.querySelector('#checkYespoAuthorization')) {
			let form = document.querySelector('#checkYespoAuthorization');
			form.addEventListener('submit', (event) => {
				event.preventDefault();
				this.checkSynchronization(form);
			});
		}
	}

	changeConfigurationStatus(action, service, nonceName, nonceAction) {
		const formData = new FormData();
		formData.append('service', service);
		formData.append('action', action);
		formData.append(nonceName, nonceAction);

		fetch(this.ajaxUrl, {
			method: 'POST',
			body: formData
		})
			.then(response => {
				if (!response.ok) {
					throw new Error('Network response was not ok');
				}
				return response.json();
			})
			.then(result => {
				if (result.success) {
					if (service === 'webtracking') {
						const status = result.data.status;

						this.updateConfigButtonState(status, this.setConfiguringWebtrackingScript);
					}
				} else {
					console.error('Business logic error:', result.data.message || 'Unknown error');
					document.querySelector(this.setConfiguringWebtrackingScript)?.removeAttribute('disabled');
				}
			})
			.catch(error => {
				console.error('Send error:', error);
				document.querySelector(this.setConfiguringWebtrackingScript)?.removeAttribute('disabled');
			});
	}
}

// Draws what every synchronization block of the page has: the key error next to the title, the state, the progress status,
// the counters and the error with its buttons. An empty value hides its part.
function yespoRenderSyncBlock(root, view) {
	const setText = (selector, text) => {
		const element = root.querySelector(selector);
		if (!element) return;
		element.textContent = text || '';
		element.hidden = !text;
	};

	setText('.yespoSyncState', view.state);
	setText('.yespoSyncStatus', view.status);
	setText('.yespoSyncKeyError', view.keyError);
	setText('.yespoSyncErrorText', view.error);

	const icon = root.querySelector('.yespoSyncIcon');
	if (icon) {
		icon.hidden = !view.keyError;
		icon.title = view.keyError || '';
	}

	const counters = root.querySelector('.yespoSyncCounters');
	if (counters) {
		counters.hidden = !view.counters;
		counters.querySelectorAll('[data-counter]').forEach(counter => {
			counter.textContent = view.counters ? view.counters[counter.dataset.counter] : '';
		});
	}

	const error = root.querySelector('.yespoSyncError');
	if (error) error.hidden = !view.error;
}

// The product sync section. The page is printed with its first state; the status is asked again while a pass goes on.
class YespoProductSync {
	constructor() {
		const data = yespoVars.productSync;
		this.root = data ? document.querySelector('.productSyncSection') : null;
		if (!this.root) return;

		this.state = data.state;
		this.texts = data.texts;
		this.ajaxUrl = yespoVars.ajaxUrl;
		this.nonces = {
			yespo_save_product_sync_settings: yespoVars.yespoSaveProductSyncSettingsNonce,
			yespo_product_sync_enable: yespoVars.yespoProductSyncEnableNonce,
			yespo_product_sync_disable: yespoVars.yespoProductSyncDisableNonce,
			yespo_product_sync_retry: yespoVars.yespoProductSyncRetryNonce,
			yespo_product_sync_status: yespoVars.yespoProductSyncStatusNonce
		};

		// number of the last request: the answer of an earlier one is out of date
		this.request = 0;
		// an action of the administrator is running
		this.busy = false;
		// the status was due while an action was running
		this.refreshDue = false;
		this.timer = null;
		// the brand fields were changed and are not saved: the state does not overwrite them
		this.brandChanged = false;
		// set by the page: follows a rejected key in its status line
		this.onUnauthorized = null;

		this.toggle = this.find('.yespoSyncToggle');
		this.dialog = this.find('.yespoSyncDialog');
		this.brandSource = this.find('.productSyncBrandSource');
		this.brandAttribute = this.find('.productSyncBrandAttribute');

		this.addEventListeners();
		this.render();
		this.schedule();
	}

	find(selector) {
		return this.root.querySelector(selector);
	}

	addEventListeners() {
		this.toggle.addEventListener('click', () => {
			if (this.state.enabled) this.askDisable();
			else this.enable();
		});
		this.find('.yespoSyncRetry').addEventListener('click', () => this.retry());
		this.find('.productSyncBrandSave').addEventListener('click', () => this.saveBrand());

		this.brandSource.addEventListener('change', () => {
			this.brandChanged = true;
			this.showMessage('');
			this.render();
		});
		this.brandAttribute.addEventListener('input', () => {
			this.brandChanged = true;
			this.showMessage('');
		});

		this.find('.yespoSyncCancel').addEventListener('click', () => this.dialog.close());
		this.find('.yespoSyncConfirm').addEventListener('click', () => {
			this.dialog.close();
			this.disable();
		});
		this.dialog.addEventListener('close', () => this.toggle.focus());
	}

	askDisable() {
		this.dialog.showModal();
		this.find('.yespoSyncCancel').focus();
	}

	enable() {
		this.act(this.toggle, async () => {
			// until the first Enable the selection shown is what gets locked, so it is saved first
			if (!this.state.brand.locked) {
				const saved = await this.sendBrand();
				if (!saved.ok) return saved;
			}
			return this.applyAnswer(await this.post('yespo_product_sync_enable'));
		});
	}

	disable() {
		this.act(this.toggle, async () => this.applyAnswer(await this.post('yespo_product_sync_disable')));
	}

	retry() {
		this.act(this.find('.yespoSyncRetry'), async () => this.applyAnswer(await this.post('yespo_product_sync_retry')));
	}

	saveBrand() {
		this.act(this.find('.productSyncBrandSave'), async () => {
			const saved = await this.sendBrand();
			if (!saved.ok) return saved;
			this.showMessage(this.texts.brandSaved, 'success');
			return null;
		});
	}

	async sendBrand() {
		const answer = await this.post('yespo_save_product_sync_settings', {
			brand_source: this.brandSource.value,
			brand_attribute: this.brandAttribute.value
		});

		if (answer.ok) {
			const source = answer.data.sources.find(item => item.value === answer.data.source);
			this.state.brand = Object.assign({}, answer.data, { label: source ? source.label : answer.data.source });
			this.brandChanged = false;
		}

		return answer;
	}

	// One action at a time: the buttons wait, the polling stops and what was asked for before is dropped. The steps answer
	// null, or the answer that failed: its message is shown and the state is read again (another administrator may have
	// changed it). The waiting buttons drop the focus, so it is put back afterwards.
	async act(button, steps) {
		if (this.busy) return;
		const stopWatching = this.watchUser(button);
		this.busy = true;
		this.request++;
		clearTimeout(this.timer);
		this.showMessage('');
		this.render();

		const failed = await steps();

		this.busy = false;
		if (failed) this.showMessage(failed.data.message || this.texts.requestFailed, 'error');
		this.render();

		if (failed || this.refreshDue) {
			this.refreshDue = false;
			// the state read here may hide or disable the button again
			await this.refresh();
		} else {
			this.schedule();
		}

		// an action started during the read above has the focus to itself
		if (!stopWatching() && !this.busy) this.restoreFocus(button);
	}

	// Watches for the user turning to something else while an action runs; the returned function ends the watch and
	// answers whether that happened.
	watchUser(button) {
		let moved = false;
		const note = event => {
			if (!button.contains(event.target)) moved = true;
		};
		const events = ['focusin', 'pointerdown'];
		events.forEach(type => document.addEventListener(type, note, true));

		return () => {
			events.forEach(type => document.removeEventListener(type, note, true));
			return moved;
		};
	}

	// the button that started the action, else the Enable / Disable button, else the title of the section
	restoreFocus(button) {
		const target = [button, this.toggle].find(element => !element.disabled && element.offsetParent !== null);
		(target || this.find('.yespoSyncHeader .yespoSyncTitle')).focus({ preventScroll: true });
	}

	applyAnswer(answer) {
		if (!answer.ok) return answer;
		this.apply(answer.data);
		return null;
	}

	// Every answer of the server is JSON, also with an error code; a refusal of an idle site comes with the code 200, so
	// only "success" tells.
	async post(action, fields = {}) {
		const data = new FormData();
		data.append('action', action);
		data.append(action + '_nonce', this.nonces[action]);
		Object.entries(fields).forEach(([name, value]) => data.append(name, value));

		let status = 0;
		let answer = null;

		try {
			const response = await fetch(this.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' });
			status = response.status;
			answer = await response.json();
		} catch (error) {
			console.error('Request failed:', action, error);
		}

		return { ok: !!answer && answer.success === true, status, data: (answer && answer.data) || {} };
	}

	async refresh() {
		if (this.busy) {
			this.refreshDue = true;
			return;
		}

		clearTimeout(this.timer);
		const request = ++this.request;
		const answer = await this.post('yespo_product_sync_status');

		if (request !== this.request) return;

		if (answer.ok) {
			this.apply(answer.data);
		} else if (answer.status === 0 || answer.status >= 500 || answer.status === 200) {
			// no answer, a server error or an unreadable answer: it may pass
			this.schedule(true);
		} else {
			// refused (for example the page is too old for its security check): asking again would not help
			this.showMessage(answer.data.message || this.texts.requestFailed, 'error');
		}
	}

	apply(state) {
		const rejected = state.idle_reason === 'unauthorized' && this.state.idle_reason !== 'unauthorized';

		this.state = state;
		if (rejected && this.onUnauthorized) this.onUnauthorized();
		this.render();
		this.schedule();
	}

	// the next request of the status: only while a pass goes on, or to repeat a request that failed
	schedule(again = false) {
		clearTimeout(this.timer);
		const running = this.state.enabled && this.state.run === 'in_progress' && !this.state.idle_reason;
		if (!this.busy && (running || again)) this.timer = setTimeout(() => this.refresh(), 5000);
	}

	// the key check of the page may find another state of the key than the one the section was printed with
	onKeyCheck(auth) {
		const reasons = { success: '', incorrect: 'unauthorized', account_taken: 'account_taken', no_key: 'no_key' };
		if (this.root && auth in reasons && reasons[auth] !== this.state.idle_reason) this.refresh();
	}

	onKeySave() {
		if (!this.root) return;
		this.showMessage('');
		this.refresh();
	}

	// another part of the page found the key rejected: the state is read unless this section shows it already
	onIdleReason(reason) {
		if (this.root && reason !== this.state.idle_reason) this.refresh();
	}

	render() {
		const state = this.state;
		const idle = !!state.idle_reason;
		let status = '';

		if (state.enabled && !idle) {
			if (state.run === 'in_progress') status = this.texts.inProgress;
			else if (state.run === 'complete') status = this.texts.complete;
		}

		this.root.hidden = !state.connected;

		yespoRenderSyncBlock(this.root, {
			state: state.enabled ? this.texts.enabled : this.texts.disabled,
			status: status,
			keyError: state.idle_reason === 'unauthorized' ? this.texts.invalidKey : '',
			counters: state.enabled ? state.counter_texts : null,
			error: state.enabled && !idle && state.run === 'error' ? state.message : ''
		});

		const summary = this.find('.yespoSyncSummary');
		summary.hidden = !state.enabled;
		summary.textContent = state.enabled ? state.summary : '';

		this.find('.yespoSyncHint').hidden = !state.account_changed;
		this.find('.productSyncBrandWarning').hidden = !state.brand.unavailable;
		this.renderBrand();

		this.toggle.textContent = state.enabled ? this.texts.disable : this.texts.enable;
		this.toggle.classList.toggle('button-primary', !state.enabled);
		this.toggle.classList.toggle('btn-light', state.enabled);
		// turning the sync off works on an idle site too; turning it on needs a brand source to be chosen until it is locked
		this.toggle.disabled = this.busy || (!state.enabled && (idle || (!state.brand.locked && !this.brandSource.value)));

		this.find('.yespoSyncRetry').disabled = this.busy;
		this.find('.productSyncBrandSave').disabled = this.busy || !this.brandSource.value;
		// a choice made while a request runs would be lost, or left out of what the first Enable locks
		this.brandSource.disabled = this.busy;
		this.brandAttribute.disabled = this.busy;
	}

	// the brand source: a form until the first Enable, then the value only
	renderBrand() {
		const brand = this.state.brand;

		this.find('.productSyncBrandEdit').hidden = brand.locked;
		this.find('.productSyncBrandView').hidden = !brand.locked;

		if (brand.locked) {
			this.brandChanged = false;
			this.find('.productSyncBrandValue').textContent = brand.source === 'attribute_name' ? `${brand.label}: ${brand.attribute}` : brand.label;
			return;
		}

		const chosen = this.brandChanged ? this.brandSource.value : brand.source;
		const offered = brand.sources.some(source => source.value === chosen);
		const options = brand.sources.map(source => new Option(source.label, source.value));

		// a stored source that is gone is not replaced by another one without a choice
		if (!offered) options.unshift(new Option(this.texts.chooseSource, ''));

		this.brandSource.replaceChildren(...options);
		this.brandSource.value = offered ? chosen : '';

		if (!this.brandChanged) this.brandAttribute.value = brand.attribute;
		this.find('.productSyncBrandName').hidden = this.brandSource.value !== 'attribute_name';
	}

	// the answer to the last action; an empty text removes it
	showMessage(message, type = '') {
		const box = this.find('.yespoSyncMessage');
		box.hidden = !message;
		box.classList.remove('notice-success', 'notice-error');
		if (type) box.classList.add('notice-' + type);
		box.querySelector('p').textContent = message;
	}
}

// The Contacts and Orders sections: the two phases of the initial export, one run with contacts first, then orders. The page
// is printed with its first state; the progress is asked again while the run goes on. The request that starts a run belongs
// to the page (YespoExportData), which hands its answer over.
class YespoExportSync {
	constructor() {
		const data = yespoVars.exportSync;

		this.blocks = Array.from(document.querySelectorAll('.exportSyncSection'));
		this.run = data.state;
		this.texts = data.texts;
		this.ajaxUrl = yespoVars.ajaxUrl;
		this.nonces = {
			yespo_get_process_export_users_data_to_esputnik: yespoVars.yespoGetProcessExportUsersDataToEsputnikNonce,
			yespo_stop_export_data_to_yespo: yespoVars.yespoStopExportDataToYespoNonce,
			yespo_resume_export_data: yespoVars.yespoResumeExportDataNonce
		};

		// number of the last request: the answer of an earlier one is out of date
		this.request = 0;
		// number of the request the shown state answers
		this.shown = 0;
		// Pause or Resume is running
		this.busy = false;
		// the progress was due while an action was running
		this.refreshDue = false;
		// the run a shown message belongs to, the message goes once the run has moved on; 'next': the run of the next
		// answer; null: the message stays
		this.messageRun = null;
		this.timer = null;
		// answers in a row that read as the switch from the contacts to the orders
		this.switchAnswers = 0;
		// set by the page: sends the request that starts a run, follows the state in its status panel and a rejected key
		this.onRestart = null;
		this.onStatus = null;
		this.onUnauthorized = null;

		this.addEventListeners();
		this.render();
		this.schedule();
	}

	addEventListeners() {
		this.blocks.forEach(block => {
			const toggle = block.querySelector('.yespoSyncToggle');
			toggle.addEventListener('click', () => this.pause(toggle));
			block.querySelectorAll('.exportSyncResume').forEach(button => {
				button.addEventListener('click', () => this.resume(button));
			});
		});
	}

	// the number of a request about to be sent: the polling waits for its answer
	start() {
		clearTimeout(this.timer);
		return ++this.request;
	}

	// shows the run of an answer, unless a later request was sent meanwhile
	apply(run, ticket) {
		if (ticket !== this.request) return;

		if (!run || typeof run.status !== 'string') {
			// not a run: the page is too old for its security check
			this.showMessage(this.texts.requestFailed);
			return;
		}

		const rejected = run.idle_reason === 'unauthorized' && this.run.idle_reason !== 'unauthorized';
		// Between the end of the contacts and the row of the orders the run reads as completed in the phase contacts, as it
		// does when it ends without orders.
		this.switchAnswers = run.status === 'completed' && run.phase === 'contacts' ? this.switchAnswers + 1 : 0;
		// an action puts the focus back itself
		const focused = this.busy ? null : document.activeElement;

		this.run = run;
		this.shown = ticket;
		if (this.messageRun === 'next') {
			// the failure of the start request is not left beside a finished run
			if (run.status === 'completed') this.showMessage('');
			else this.messageRun = run;
		} else if (this.messageRun && (run.status !== this.messageRun.status || run.phase !== this.messageRun.phase)) {
			this.showMessage('');
		}
		if (this.onStatus) this.onStatus(run);
		if (rejected && this.onUnauthorized) this.onUnauthorized();
		this.render();
		this.keepFocus(focused);
		this.schedule();
	}

	// The next request of the progress: while the run goes on or the data of the plugin is updated, or to repeat a request
	// that failed; else once, when a pause of the account ends.
	schedule(again = false) {
		clearTimeout(this.timer);
		const running = this.run.status === 'active' && !this.run.idle_reason && !this.isOrdersWaiting(this.run);
		const switching = this.switchAnswers > 0 && this.switchAnswers <= 3;
		let delay = 0;

		if (running || switching || again || this.run.migrating_text) delay = 5000;
		else if (this.run.pause_left > 0) delay = (this.run.pause_left + 1) * 1000;

		if (!this.busy && delay) this.timer = setTimeout(() => this.refresh(), delay);
	}

	// reads the progress: it starts and changes nothing
	async refresh() {
		if (this.busy) {
			this.refreshDue = true;
			return;
		}

		const ticket = this.start();
		const answer = await this.send('yespo_get_process_export_users_data_to_esputnik');

		if (ticket !== this.request) return;

		if (answer.status === 200 && answer.data && typeof answer.data.status === 'string') {
			// an earlier version left a run that reads as blocked: once it moves again the page asks for it anew
			if (this.isBlocked(this.run) && answer.data.status === 'active' && !this.isBlocked(answer.data) && this.onRestart) {
				this.onRestart();
			} else {
				this.apply(answer.data, ticket);
			}
		} else if (answer.status === 0 || answer.status >= 500 || answer.data === undefined) {
			// no answer, a server error or an unreadable answer: it may pass
			this.schedule(true);
		} else {
			// refused: asking again would not help
			this.showMessage(this.getFailureText(answer, this.texts.requestFailed));
		}
	}

	// The answer of an AJAX action: the HTTP status (0 without an answer) and the decoded JSON, undefined when it cannot be read.
	async send(action) {
		let status = 0;
		let data;

		try {
			const response = await fetch(`${this.ajaxUrl}?action=${action}&${action}_nonce=${this.nonces[action]}`, { credentials: 'same-origin' });
			status = response.status;
			data = await response.json();
		} catch (error) {
			console.error('Request failed:', action, error);
		}

		return { status, data };
	}

	// the message of a refusal ({reason, message}), else the given text
	getFailureText(answer, text) {
		return answer.data?.data?.message || text;
	}

	pause(button) {
		this.act(button, async ticket => {
			const answer = await this.send('yespo_stop_export_data_to_yespo');

			if (answer.status === 200 && answer.data && typeof answer.data.status === 'string') {
				this.apply(answer.data, ticket);
				return '';
			}

			return this.getFailureText(answer, this.texts.error);
		});
	}

	resume(button) {
		this.act(button, async () => {
			const answer = await this.send('yespo_resume_export_data');

			// the answer of a resumed run is its percent only; a refusal leaves the run paused
			if (answer.status !== 200 || answer.data?.success === false) return this.getFailureText(answer, this.texts.error);

			if (this.onRestart) await this.onRestart();
			return '';
		});
	}

	// One action at a time: the buttons wait, the polling stops and what was asked for before is dropped. The step answers the
	// message of a refusal, an empty text otherwise. The state is read again when the action has not shown a newer one.
	async act(button, step) {
		if (this.busy) return;
		this.busy = true;
		const ticket = this.start();
		this.showMessage('');
		this.render();

		const refusal = await step(ticket);

		this.busy = false;
		if (refusal) this.showMessage(refusal, this.run);
		this.render();
		this.restoreFocus(button);

		const due = this.refreshDue;
		this.refreshDue = false;

		if (refusal || due || this.shown < ticket) this.refresh();
		else this.schedule();
	}

	// the waiting button dropped the focus: back to it, else to the button that took its place, else to the title
	restoreFocus(button) {
		if (document.activeElement && document.activeElement !== document.body) return;

		const block = button.closest('.exportSyncSection');
		const targets = [button, ...block.querySelectorAll('.yespoSyncToggle, .exportSyncResume'), block.querySelector('.yespoSyncTitle')];
		targets.find(element => !element.disabled && element.offsetParent !== null)?.focus({ preventScroll: true });
	}

	// A new state hid the focused button of a section: the focus goes to the Pause or Resume button that is there now, else to
	// the title of the section it was in. Focus that is elsewhere is left alone.
	keepFocus(focused) {
		const block = this.blocks.find(item => item.contains(focused));
		if (!block || focused.offsetParent !== null) return;

		const buttons = this.blocks.filter(item => item !== block).flatMap(item => Array.from(item.querySelectorAll('.yespoSyncToggle, .exportSyncResume')));
		const target = buttons.find(element => !element.disabled && element.offsetParent !== null) || block.querySelector('.yespoSyncTitle');
		target.focus({ preventScroll: true });
	}

	// The key check of the page may find another state of the key than the one shown: the progress is read then. Answers
	// whether the page may write the verdict in its status line: not over a newer answer about the progress, and not when the
	// site is idle for a reason the check does not look at.
	onKeyCheck(auth) {
		const reasons = { success: '', incorrect: 'unauthorized', account_taken: 'account_taken', no_key: 'no_key' };
		if (!(auth in reasons) || reasons[auth] === this.run.idle_reason) return true;

		this.refresh();
		return !this.shown && !['site_flag', 'plugin_inactive'].includes(this.run.idle_reason);
	}

	onKeySave() {
		this.showMessage('');
	}

	// another part of the page found the key rejected: the progress is read unless these sections show it already
	onIdleReason(reason) {
		if (reason !== this.run.idle_reason) this.refresh();
	}

	// an orders run is open and WooCommerce is not active: nothing can move it, but it is shown
	isOrdersWaiting(run) {
		return !run.woocommerce && run.phase === 'orders' && !['none', 'completed'].includes(run.status);
	}

	// the orders have no section without WooCommerce, except for an open run
	isOnPage(phase) {
		return phase !== 'orders' || this.run.woocommerce || this.isOrdersWaiting(this.run);
	}

	// a run that an earlier version left active with the code 0: Yespo did not answer
	isBlocked(run) {
		return run.status === 'active' && run.code === '0';
	}

	render() {
		const run = this.run;
		const idle = !!run.idle_reason;
		const statusTexts = {
			none: this.texts.notStarted,
			active: this.texts.inProgress,
			stopped: this.texts.paused,
			completed: this.texts.complete
		};

		this.blocks.forEach(root => {
			const phase = root.dataset.phase;
			const block = run.blocks[phase];
			// the notices and the buttons of the run are in the block of the phase it is in
			const current = run.phase === phase;
			const blocked = current && (this.isBlocked(run) || (block.status === 'error' && run.code === '555'));
			const failed = blocked || (current && block.status === 'error');
			const waiting = current && this.isOrdersWaiting(run);
			const shows = (selector, visible) => {
				root.querySelectorAll(selector).forEach(element => element.hidden = !visible);
			};

			root.hidden = !run.connected || !this.isOnPage(phase);

			let error = '';
			// an open run without WooCommerce has no error box, unless the key was rejected: nothing can be done about it there
			if (failed && !idle && (!waiting || run.code === '401')) {
				if (blocked) error = this.texts.blocked;
				else error = run.code === '401' ? this.texts.invalidKey : this.texts.error;
			}

			yespoRenderSyncBlock(root, {
				status: idle || failed ? '' : statusTexts[block.status],
				keyError: run.idle_reason === 'unauthorized' ? this.texts.invalidKey : '',
				counters: block.counters,
				error: error
			});

			const running = current && !waiting && !idle && !failed && block.status === 'active';

			shows('.yespoSyncToggle', running);
			shows('.exportSyncNote', running);
			shows('.exportSyncPaused', current && !waiting && !idle && block.status === 'stopped');
			shows('.exportSyncNoOrders', waiting && !idle);
			shows('.yespoSyncSummary', block.status === 'completed');
			// no Resume for a rejected key; nothing to press while an earlier version's run is blocked
			shows('.yespoSyncError .exportSyncResume', !blocked && !waiting && run.code !== '401');
			shows('.exportSyncSupport', !blocked);

			this.showNotice(root, '.exportSyncWaiting', current && !waiting && block.status === 'active' ? run.pause_text : '');
			this.showNotice(root, '.exportSyncMigrating', phase === 'contacts' ? run.migrating_text : '');

			root.querySelectorAll('.yespoSyncToggle, .exportSyncResume').forEach(button => button.disabled = this.busy);
		});
	}

	// a notice of a section; an empty text hides it
	showNotice(root, selector, text) {
		const box = root.querySelector(selector);
		box.hidden = !text;
		box.querySelector('p').textContent = text;
	}

	// the request that starts a run got an empty answer: the message belongs to the state that is read next
	showFailure() {
		this.showMessage(this.texts.requestFailed, 'next');
	}

	// The message of a refusal, in the section of the phase the run is in (the first one when that section is not there); an
	// empty text removes it. messageRun: see the constructor.
	showMessage(message, messageRun = null) {
		this.messageRun = message ? messageRun : null;
		const current = this.blocks.find(block => block.dataset.phase === this.run.phase && this.isOnPage(this.run.phase)) || this.blocks[0];

		this.blocks.forEach(block => this.showNotice(block, '.yespoSyncMessage', block === current ? message : ''));
	}
}

const yespoProductSync = new YespoProductSync();
new YespoExportData(yespoProductSync, new YespoExportSync());