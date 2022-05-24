import React from "react";
import ReactDOM from "react-dom";
// import FetchData from "./log/Fetchdata";
import Settings from "../components/settings/index";
import './style.css';

document.addEventListener("DOMContentLoaded", function () {
    if (document.getElementById("wml-settings") !== null) {
        ReactDOM.render(<Settings />, document.getElementById("wml-settings"));
    }
});
