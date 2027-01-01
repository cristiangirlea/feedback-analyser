# Release metadata stays out of normal Compose builds and their layer cache.
variable "SOURCE" {
  validation {
    condition = SOURCE != ""
    error_message = "SOURCE is required for release images"
  }
}
variable "REVISION" {
  validation {
    condition = REVISION != ""
    error_message = "REVISION is required for release images"
  }
}
variable "VERSION" {
  validation {
    condition = VERSION != ""
    error_message = "VERSION is required for release images"
  }
}

target "metadata" {
  labels = {
    "org.opencontainers.image.source" = SOURCE
    "org.opencontainers.image.revision" = REVISION
    "org.opencontainers.image.version" = VERSION
  }
}

target "app" { inherits = ["metadata"] }
target "web" { inherits = ["metadata"] }
target "analyst" { inherits = ["metadata"] }
target "proxy" { inherits = ["metadata"] }
target "backup" { inherits = ["metadata"] }
