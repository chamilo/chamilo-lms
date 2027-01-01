export default class SubmissionError extends Error {
  constructor(errors) {
    console.log("SubmissionError class")
    super(errors?._error || "Submit Validation Failed")
    this.errors = errors
    Error.captureStackTrace(this, this.constructor)
    this.name = this.constructor.name

    return this
  }
}
