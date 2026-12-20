import { Component } from '@angular/core';
import { buildInfo } from '../../../environments/build-info';

@Component({
  selector: 'app-pipeline',
  standalone: true,
  template: `
    <h1>Pipeline</h1>
    <p class="t-muted">From a code change to a running system: push to GitHub, test each part and then all of
      them together, publish, deploy, and configure the containers.</p>

    <ol class="steps">
      @for (s of steps; track s.title) {
        <li class="panel step">
          <span class="n">{{ $index + 1 }}</span>
          <div><div class="st">{{ s.title }}</div><div class="t-muted t-13">{{ s.detail }}</div></div>
        </li>
      }
    </ol>

    <div class="panel">
      <h3>Current build</h3>
      <p class="mono">SHA {{ build.sha }}{{ build.runNumber ? ' · run #' + build.runNumber : '' }}
        {{ build.builtAt ? ' · ' + build.builtAt : ' · local dev build' }}</p>
      <p class="t-muted t-12">The build tag changes after each deployment.
        See the <a [href]="repo">repository</a>, the <a [href]="repo + '/actions'">workflow runs</a> and the
        <a href="https://0xmudasir.github.io/smell-risk-cicd/">GitHub Pages site</a>.</p>
    </div>
  `,
  styles: [`
    .steps { list-style: none; padding: 0; display: flex; flex-direction: column; gap: 10px; }
    .step { display: flex; align-items: flex-start; gap: 12px; }
    .n { flex: none; width: 26px; height: 26px; border-radius: 50%; background: var(--accent); color: #fff;
         display: grid; place-items: center; font-size: 13px; font-weight: 600; }
    .st { font-weight: 600; }
    .mono { font-family: var(--font-mono); }
  `],
})
export class PipelineComponent {
  build = buildInfo;
  repo = 'https://github.com/0xMudasir/smell-risk-cicd';
  steps = [
    { title: 'Develop in VS Code', detail: 'Python ML pipeline, PHP API and Angular app on Windows.' },
    { title: 'Commit and push', detail: 'One branch per piece of work, Conventional Commits, and a pull request into main.' },
    { title: 'GitHub repository', detail: 'Code, results and the public dataset file. The 618 MB raw dataset stays out of Git.' },
    { title: 'PHP API', detail: 'The public REST API. It validates input, calls the Flask ML service, and keeps the prediction history.' },
    { title: 'Flask ML service', detail: 'Internal only. It loads the XGBoost model and returns the prediction with its explanation.' },
    { title: 'Docker Compose', detail: 'One command starts three containers: the web app, the PHP API and the ML service.' },
    { title: 'Backend CI and Frontend CI', detail: 'Separate workflows, so a failure shows which side broke.' },
    { title: 'Integration E2E', detail: 'Starts all three containers and tests them through a real browser. Required before merging to main.' },
    { title: 'GitHub Pages', detail: 'After a green E2E run on main, the static research site is built and deployed.' },
    { title: 'Container registry (GHCR)', detail: 'The same green run publishes the three images, tagged with the commit.' },
    { title: 'AWS EC2', detail: 'The deployment scripts set up one Ubuntu server that pulls the images and runs the full app.' },
    { title: 'Ansible', detail: 'Installs the monitoring tools in every container and checks that a second run changes nothing.' },
  ];
}
