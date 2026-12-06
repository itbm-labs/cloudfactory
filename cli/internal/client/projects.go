package client

// WebsiteProject is the project and the environment of a website (docs/projects.md). A
// website in no project has none. Variables has the names of the variables that the website
// gets from the project and the environment. The API does not give the values.
type WebsiteProject struct {
	ID              string   `json:"id"`
	Name            string   `json:"name"`
	EnvironmentID   string   `json:"environmentId"`
	EnvironmentName string   `json:"environmentName"`
	Variables       []string `json:"variables"`
}
