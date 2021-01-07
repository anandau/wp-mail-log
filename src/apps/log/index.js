import React from "react";
import ReactDOM from "react-dom";

document.addEventListener("DOMContentLoaded", function () {
    if (document.getElementById("") !== null) {
        console.log("hello");
        ReactDOM.render(<div>Hello</div>, document.getElementById("wp-log"));
    }
});