import React from "react";
import ReactDOM from "react-dom";
// import FetchData from "./log/Fetchdata";
import Main from "../components/log/index";

document.addEventListener("DOMContentLoaded", function () {
  if (document.getElementById("wml-content") !== null) {
    ReactDOM.render(<Main />, document.getElementById("wml-content"));
  }
});
