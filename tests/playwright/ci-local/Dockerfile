# A light Ubuntu 26.04, close to the runners of GitHub (https://github.com/beeznest/gh-ci-runner), with the commit to test
# and its dependencies, prepared once for all the jobs by the steps of the CI. Only for the machine where ci-local.sh runs:
# do not publish it.
FROM ghcr.io/beeznest/gh-ci-runner:26.04@sha256:790d580346eec0025101a4c3708778a49dc1d7b6c3cf96ba3271c5ca805b162e
ARG PHP=8.3
WORKDIR /home/runner/work/chamilo-lms/chamilo-lms
RUN chown -R runner: /home/runner/work
COPY --chown=runner:runner repo/ ./
COPY extract-steps.py run-steps.sh /opt/ci/
RUN python3 /opt/ci/extract-steps.py . /opt/ci "$PHP" && chmod -R a+rX /opt/ci
USER runner
RUN bash /opt/ci/run-steps.sh /opt/ci/build
USER root
