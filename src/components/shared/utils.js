export const setToLocalStorage = (key, data) => {
	window.localStorage.setItem(key, JSON.stringify(data));
};

export const getFromLocalStorage = (key) =>
	JSON.parse(window.localStorage.getItem(key));

export const deleteFromLocalStorage = (key) =>
	window.localStorage.removeItem(key);

export const generateRandomNumber = (min = 2, max = 25) =>
	Math.random() * (max - min) + min;
