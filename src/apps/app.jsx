import React from "react";
import ReactDOM from "react-dom";
import FetchData from "./log/Fetchdata";
import Main from "./log/index";

document.addEventListener("DOMContentLoaded", function () {
  if (document.getElementById("wp-log") !== null) {
    console.log("LMain");
    ReactDOM.render(<Main />, document.getElementById("wp-log"));
  }
});
