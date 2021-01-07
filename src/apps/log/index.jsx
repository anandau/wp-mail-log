import React from "react";
import ReactDOM from "react-dom";
import FetchData from "./fetchdata";


document.addEventListener("DOMContentLoaded", function () {
    if (document.getElementById("wp-log") !== null) {
        console.log("LMain");
        ReactDOM.render(<FetchData/>, document.getElementById("wp-log"));
    }
});