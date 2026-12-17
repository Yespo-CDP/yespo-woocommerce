class YespoTracker
{
	constructor(action = null) {
		this.ajaxUrl = trackingData.ajaxUrl;
		this.getCartContentNonce = trackingData.getCartContentNonce;
		this.getAppInboxAuthToken = trackingData.getAppInboxAuthToken;
		this.getAuthCallbackNonce = trackingData.getAuthCallbackNonce;
		this.action = action;
		this.blogId = trackingData.blogId;

		if (trackingData.category) this.category = trackingData.category;
		if (trackingData.product) this.product = trackingData.product;
		if (trackingData.cart) this.cart = trackingData.cart;

		if (trackingData.front) this.front = trackingData.front;
		if (trackingData.notFound) this.notFound = trackingData.notFound;
		if (trackingData.customerData) this.customerData = trackingData.customerData;

		this.start();
	}

	start(){

		if(this.category && this.action === null) this.sendCategory(this.category);
		if(this.product && this.action === null) this.sendProduct(this.product);
		if(this.cart && this.action === null) this.sendCart(this.cart);

		if(this.front && this.action === null) this.sendFront(this.front);
		if(this.notFound && this.action === null) this.sendNotFound(this.notFound);

		if(this.customerData && this.action === null) this.sendCustomerData(this.customerData);
	}

	// Name of the key that keeps the flag "a product was added" in the tab session.
	static get storageProductAdded(){
		return 'productAdded';
	}


	sendCategory(category){
		eS('sendEvent', 'CategoryPage', { "CategoryPage": { "categoryKey": category.categoryKey } });
	}

	sendFront(front){
		eS('sendEvent', front.frontKey );
	}

	sendNotFound(notFound){
		eS('sendEvent', notFound.notFoundKey );
	}

	sendProductImpressions(elements) {
		const impressions = this.generateImpressions(elements);
		eS('sendEvent', 'ProductImpressions', { ProductImpression: impressions,});
	}

	sendProduct(product){
		eS('sendEvent', 'ProductPage', { 'ProductPage': { 'productKey': product.id, 'price': product.price, 'isInStock': parseInt(product.stock) } });
	}

	sendCart(cart){
		if (typeof cart.cartPageKey === 'string' && cart.cartPageKey === 'StatusCartPage') eS('sendEvent', cart.cartPageKey);
	}

	// CustomerData goes from the browser, once per tab session and site of the network.
	sendCustomerData(customerData){
		const userId = String(parseInt(customerData.externalCustomerId, 10));
		const storageKey = 'yespo_customer_data_sent_' + this.blogId;

		try {
			if (sessionStorage.getItem(storageKey) === userId) return;
		} catch (err) {
			return;
		}

		eS('sendEvent', 'CustomerData', { 'CustomerData': { 'externalCustomerId': parseInt(customerData.externalCustomerId, 10), 'user_email': String(customerData.user_email), 'user_name': String(customerData.user_name), 'user_phone': String(customerData.user_phone) } });

		try {
			sessionStorage.setItem(storageKey, userId);
		} catch (err) {
			// The flag is not kept: the event is sent again on the next page.
		}
	}

	cartMapping(cart){
		let status = [];
		if (cart && cart.products && (this.action === 'cart' || this.action === 'cart_batch')) {
			cart.products.forEach(product => {
				status.push({
					'productKey': String(product.productKey),
					'price': String(product.price),
					'quantity': String(product.quantity),
					'currency': String(product.currency)
				});
			});
		}

		return status;
	}

	thankYouPageMapping(purchase){
		let items = [];
		if (purchase && purchase.PurchasedItems) {
			purchase.PurchasedItems.forEach(product => {
				items.push({
					'productKey': String(product.productKey),
					'price': String(product.price),
					'quantity': String(product.quantity),
					'currency': String(product.currency)
				});
			});
		}

		return items;
	}

	getCartData(cart){
		let xhr = new XMLHttpRequest();
		let url = this.ajaxUrl;

		xhr.open('POST', url, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');

		xhr.onreadystatechange = () => {
			if (xhr.readyState === 4 && xhr.status === 200) {
				let response = JSON.parse(xhr.responseText);
				if (((response.data.cart && response.data.cart.products && response.data.cart.products.length > 0) && cart === 'cart') || cart === 'cart_empty' || cart === 'cart_batch') this.sendCart(response.data.cart);
			}
		};

		let data = 'action=yespo_get_cart_contents&yespo_get_cart_nonce_name=' + encodeURIComponent(this.getCartContentNonce);
		xhr.send(data);
	}

	static trackCartChanges(){
		jQuery(document.body).on('updated_cart_totals', function(){
			if (typeof window.trackingData !== 'undefined' && typeof eS === 'function') {
				new YespoTracker('cart');
			}
		});
	}

	static interceptFetch() {
		const originalFetch = window.fetch;
		let hasTriggered = false;
		window.fetch = function () {
			const request = arguments[0];
			let requestUrl = '';
			if (typeof request === 'string') {
				requestUrl = request;
			} else if (request instanceof URL) {
				requestUrl = request.href;
			} else if (request instanceof Request) {
				requestUrl = request.url;
			}
			if (requestUrl.includes('/wc/store/v1/batch') && !hasTriggered) {
				hasTriggered = true;
				return originalFetch.apply(this, arguments)
					.then(function (response) {
						new YespoTracker('cart_batch');
						setTimeout(function () {
							hasTriggered = false;
						}, 3000);
						return response;
					})
					.catch(function (error) {
						hasTriggered = false;
						throw error;
					});
			}
			return originalFetch.apply(this, arguments);
		};
	}

	static interceptXMLHttpRequest() {
		const originalOpen = XMLHttpRequest.prototype.open;
		const originalSend = XMLHttpRequest.prototype.send;
		let hasTriggered = false;
		let storaged = sessionStorage.getItem(YespoTracker.storageProductAdded);

		XMLHttpRequest.prototype.open = function (method, url) {
			if ( (url.includes('wc-ajax=add_to_cart') || url.includes('wc-ajax=get_refreshed_fragments')  ) && (storaged !== 'true')  && !hasTriggered ) {

				hasTriggered = true;
				sessionStorage.removeItem(YespoTracker.storageProductAdded);
				setTimeout(() => {
					new YespoTracker('cart');
					hasTriggered = false;
				}, 2000);
			}
			originalOpen.apply(this, arguments);
		};

		XMLHttpRequest.prototype.send = function () {
			originalSend.apply(this, arguments);
		};
	}

	static emptyCart(){
		document.addEventListener('click', function(event) {
			if (event.target.closest('a[href*="remove_item"]')) {
				let cartItems = document.querySelectorAll('.cart_item');
				if (cartItems.length < 2) {
					new YespoTracker('cart_empty');
				}
			}
		});
	}


	static addProductStorage(){
		const addToCartButton = document.querySelector('.single_add_to_cart_button');

		if (addToCartButton) {
			addToCartButton.addEventListener('click', function(event) {
				sessionStorage.setItem(YespoTracker.storageProductAdded, 'true');
			});
		}
	}

	static getProductStorage(){
		if (sessionStorage.getItem(YespoTracker.storageProductAdded) === 'true') {
			new YespoTracker('cart');
			sessionStorage.removeItem(YespoTracker.storageProductAdded);
		}
	}

	static init(){
		if (typeof window.trackingData !== 'undefined' && typeof eS === 'function') {
			new YespoTracker();

			YespoTracker.trackCartChanges();
			if(!document.body.classList.contains('woocommerce-checkout')) {
				YespoTracker.interceptXMLHttpRequest();
				YespoTracker.interceptFetch();
			}
			YespoTracker.emptyCart();
			YespoTracker.addProductStorage();
			YespoTracker.getProductStorage();
		}
	}

	//used in webTracking Script code
	getAuthCallback() {
		return new Promise((resolve, reject) => {
			let xhr = new XMLHttpRequest();
			let action = 'yespo_get_app_inbox_auth_token_action';
			xhr.open('POST', this.ajaxUrl, true);
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');

			xhr.onreadystatechange = function () {
				if (xhr.readyState === 4) {
					if (xhr.status === 200) {

						try {
							let response = JSON.parse(xhr.responseText);

							if (response && response.success && response.token) {
								resolve(response.token);
							} else {
								reject('');
							}
						} catch (e) {
							reject('');
						}
					} else {
						reject('');
					}
				}
			};

			xhr.send(
				'action=' + action +
				'&yespo_get_app_inbox_auth_token_nonce=' + encodeURIComponent(this.getAuthCallbackNonce)
			);
		});
	}
	/*** Observer Interaction functions ***/
	//mapping
	generateImpressions(elements) {
		if (!Array.isArray(elements) || elements.length === 0) {
			return [];
		}

		return elements.map(element => {
			const productId = element || '';
			const containerType = element.container_type || '';

			return {
				product_id: productId,
				container_type: containerType,
			};
		});
	}

	callbackObserver(entries, observer) {
		let products = [];
		entries.forEach(entry => {
			if (entry.isIntersecting) {
				const postClass = Array.from(entry.target.classList).find(cls => /^post-\d+$/.test(cls));

				if (postClass) {
					const match = postClass.match(/^post-(\d+)$/);
					if (match) {
						const id = match[1];
						products.push(id);
					}
				}
			}
		});
		if (products.length > 0) this.sendProductImpressions(products);
	}


	//create options
	optionsObserver() {
		return {
			root: null,
			rootMargin: '0px',
			threshold: 0.5,
		};
	}

	startObserver(observed) {
		const observer = new IntersectionObserver(this.callbackObserver.bind(this), this.optionsObserver());
		const elements = document.querySelectorAll(observed);
		elements.forEach(element => observer.observe(element));
	}
}

document.addEventListener('DOMContentLoaded', YespoTracker.init);